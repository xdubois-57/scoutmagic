<?php

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\EmailDomainValidator;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailAdditionOutcome;
use Core\Member\MemberEmailException;
use Core\Member\MemberEmailRepository;
use Core\Mail\Feedback\Bounce\BounceCategory;
use Core\Mail\Feedback\Bounce\BounceService;
use Core\Mail\Feedback\Bounce\BounceSeverity;
use Core\Mail\Feedback\Bounce\BounceStateRepository;
use Core\Member\MemberEmailService;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
// This class builds its doubles once (in setUp() or a shared helper) and
// hands the same ones to every test: some tests set expectations on
// them, the others only need their answers, and PHPUnit would report
// each of those as a mock with no expectation (issue #665).
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class MemberEmailServiceTest extends TestCase
{
    /**
     * Record every address `MailService::send()` is handed, in order.
     *
     * A doubled `send()` with no argument constraint accepts any
     * argument, so counting sends says a message left and says nothing
     * about where it went. Measured on this very file: replacing
     * `to: $to` in MemberEmailService with a fixed foreign address left
     * all forty-six tests green — a hundred and three assertions, not one
     * of them looking at the recipient (issue #439).
     *
     * That matters more here than almost anywhere: the thing being
     * delivered is an address-confirmation link. Sent to the wrong
     * person, it hands them the means to attach an address to somebody
     * else's profile.
     *
     * @param list<string> $recipients written to by the double
     */
    private function recordRecipients(InvocationOrder $times, array &$recipients): void
    {
        $this->mailService->expects($times)
            ->method('send')
            ->willReturnCallback(function (...$arguments) use (&$recipients): void {
                $recipients[] = (string) $arguments[0];
            });
    }

    private \PDO $pdo;
    private EncryptionService $encryption;
    private MemberEmailRepository $repository;
    private MemberEmailService $service;
    private BounceStateRepository $bounceStates;
    private MailService&\PHPUnit\Framework\MockObject\MockObject $mailService;
    private int $memberId;
    private \Core\Config\SettingService $settingService;
    private int $lastRowId = 0;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new MemberEmailRepository($this->pdo, $this->encryption);
        $this->mailService = $this->createMock(MailService::class);
        $connection = Connection::withPdo($this->pdo);

        $twig = \Tests\TestTwig::create();
        $this->settingService = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $this->settingService->register('current_scout_year_id', '0', 'number', 'Année publique', 'Année publique');

        // Always-true stub — these tests exercise addEmail()'s own logic,
        // not a real DNS lookup (Core\Member\EmailDomainValidatorTest
        // covers the real implementation separately).
        $alwaysValidDomain = new class extends EmailDomainValidator {
            public function hasValidDomain(string $email): bool
            {
                return true;
            }
        };

        $this->service = new MemberEmailService(
            $this->repository,
            $this->mailService,
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $twig),
            new JournalService(new JournalRepository($this->pdo)),
            new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new \Core\Badge\MemberBadgeRepository($this->pdo))
),
            new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository($connection, $this->encryption),
    memberEmailRepo: $this->repository
),
            new ScoutYearService($this->pdo),
            'https://example.test',
            'Test Unité',
            $alwaysValidDomain,
            // A REAL bounce service over the same database, not null.
            // With null every bounce question answers « jamais rebondi »
            // before touching anything, and a test asserting « l'adresse
            // bloquée est exclue » would pass whatever the code does.
            new BounceService($this->bounceStates = new BounceStateRepository($this->pdo, $this->encryption)),
            actions: new \Core\Security\AccountActionLog($this->pdo),
            scoutYearResolver: new \Core\ScoutYear\ScoutYearResolver(
                new ScoutYearService($this->pdo),
                $this->settingService,
                new MemberYearRepository($this->pdo)
            )
        );

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK1')");
        $this->memberId = (int) $this->pdo->lastInsertId();
    }

    /**
     * Staff d'U section with a configured email — needed for the
     * unsubscribe-notification tests below.
     */
    private function createStaffDuSectionWithEmail(string $email): void
    {
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('STAFFDU', \"Staff d'U\", 50)");
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name, email) VALUES ('STAFFDU', ?, \"Staff d'U\", ?)");
        $stmt->execute([$branchId, $email]);
    }

    // --- addEmail() ---

    public function testAddEmailRejectsInvalidFormat(): void
    {
        $this->expectException(MemberEmailException::class);
        $this->service->addEmail($this->memberId, 'not-an-email', null);
    }

    /**
     * Module addendum: "limit typos" via a DNS check on the domain — a
     * well-formed address whose domain doesn't resolve must still be
     * rejected.
     */
    public function testAddEmailRejectsAnUnresolvableDomain(): void
    {
        $neverValidDomain = new class extends EmailDomainValidator {
            public function hasValidDomain(string $email): bool
            {
                return false;
            }
        };
        $service = new MemberEmailService(
            $this->repository,
            $this->mailService,
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $this->createStub(\Twig\Environment::class)),
            new JournalService(new JournalRepository($this->pdo)),
            new SectionService(
    new SectionRepository(Connection::withPdo($this->pdo)),
    new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption, new \Core\Badge\MemberBadgeRepository($this->pdo))
),
            new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
),
            new ScoutYearService($this->pdo),
            'https://example.test',
            'Test Unité',
            $neverValidDomain
        );

        $this->mailService->expects($this->never())->method('send');
        $this->expectException(MemberEmailException::class);
        $service->addEmail($this->memberId, 'someone@this-domain-does-not-resolve.invalid', null);
    }

    public function testAddEmailCreatesAPendingRowAndSendsConfirmation(): void
    {
        $recipients = [];
        $this->recordRecipients($this->once(), $recipients);

        $row = $this->service->addEmail($this->memberId, 'Secondary@Example.com', null)->row;

        // The address that was added, normalised — and nobody else's.
        $this->assertSame(['secondary@example.com'], $recipients);
        $this->assertSame('secondary@example.com', $row->email);
        $this->assertTrue($row->isPending());
        $this->assertSame(MemberEmail::SOURCE_MANUAL, $row->source);
    }

    public function testAddEmailCapsTheNumberOfSelfAddedAddresses(): void
    {
        // Five unique addresses are allowed; the sixth is refused before it
        // creates a row or sends a confirmation — the mail-bomb cap (audit
        // M15). Exactly five sends.
        $recipients = [];
        $this->recordRecipients($this->exactly(5), $recipients);

        for ($i = 1; $i <= 5; $i++) {
            $this->service->addEmail($this->memberId, "addr{$i}@example.com", null);
        }

        // Five sends AND five different addresses, each the one just
        // added: a cap that let five confirmations leave for the same
        // address would count the same.
        $this->assertSame(
            ['addr1@example.com', 'addr2@example.com', 'addr3@example.com', 'addr4@example.com', 'addr5@example.com'],
            $recipients
        );

        try {
            $this->service->addEmail($this->memberId, 'one-too-many@example.com', null);
            $this->fail('Expected a MemberEmailException for exceeding the cap.');
        } catch (MemberEmailException $e) {
            $this->assertStringContainsString('maximum', $e->getMessage());
        }

        $this->assertCount(5, $this->repository->findByMember($this->memberId));
    }

    /**
     * Issue #2042: removing an address takes its row, the cap above and the
     * resend cooldown with it, so add-and-remove in a loop mailed any
     * address without bound.
     */
    public function testAddingAndRemovingInALoopStopsSendingAfterTheBudget(): void
    {
        $recipients = [];
        $this->recordRecipients($this->exactly(MemberEmailService::CONFIRMATIONS_PER_WINDOW), $recipients);

        for ($i = 1; $i <= MemberEmailService::CONFIRMATIONS_PER_WINDOW; $i++) {
            $row = $this->service->addEmail($this->memberId, 'stranger@example.com', 7)->row;
            $this->service->deleteEmail($this->memberId, $row->id, 7);
        }

        foreach (['stranger@example.com', 'another@example.com'] as $address) {
            try {
                $this->service->addEmail($this->memberId, $address, 7);
                $this->fail('Expected a MemberEmailException once the budget is spent.');
            } catch (MemberEmailException $e) {
                $this->assertStringContainsString('24 heures', $e->getMessage());
            }
        }
        $this->assertSame([], $this->repository->findByMember($this->memberId), 'a refusal writes no row');
    }

    public function testAResendSpendsTheSameBudget(): void
    {
        $recipients = [];
        $this->recordRecipients($this->once(), $recipients);
        $actions = new \Core\Security\AccountActionLog($this->pdo);
        for ($i = 1; $i < MemberEmailService::CONFIRMATIONS_PER_WINDOW; $i++) {
            $actions->record('member_email.confirmation:' . $this->memberId, 7);
        }
        $row = $this->service->addEmail($this->memberId, 'last@example.com', 7)->row;
        // Past the resend cooldown.
        $this->pdo->exec("UPDATE member_emails SET last_confirmation_sent_at = '2026-01-01 00:00:00'");

        foreach (
            [
                fn () => $this->service->resendConfirmation($this->memberId, $row->id, 7),
                fn () => $this->service->addEmail($this->memberId, 'last@example.com', 7),
            ] as $again
        ) {
            try {
                $again();
                $this->fail('Expected a MemberEmailException once the budget is spent.');
            } catch (MemberEmailException $e) {
                $this->assertStringContainsString('24 heures', $e->getMessage());
            }
        }
    }

    /** The window is a day: sends made 23 hours ago still count. */
    public function testSendsMadeEarlierTheSameDayStillSpendTheBudget(): void
    {
        $actions = new \Core\Security\AccountActionLog($this->pdo);
        for ($i = 0; $i < MemberEmailService::CONFIRMATIONS_PER_WINDOW; $i++) {
            $actions->record('member_email.confirmation:' . $this->memberId, 7);
        }
        $this->pdo->prepare('UPDATE account_action_log SET created_at = ?')
            ->execute([\Core\Config\AppClock::now()->modify('-23 hours')->format('Y-m-d H:i:s')]);
        $this->mailService->expects($this->never())->method('send');

        $this->expectException(MemberEmailException::class);

        $this->service->addEmail($this->memberId, 'late@example.com', 7);
    }

    public function testTheConfirmationBudgetIsPerAccountAndPerMember(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK2')");
        $sibling = (int) $this->pdo->lastInsertId();
        $actions = new \Core\Security\AccountActionLog($this->pdo);
        for ($i = 0; $i < MemberEmailService::CONFIRMATIONS_PER_WINDOW; $i++) {
            $actions->record('member_email.confirmation:' . $this->memberId, 7);
        }
        $recipients = [];
        $this->recordRecipients($this->exactly(2), $recipients);

        $this->service->addEmail($sibling, 'sibling@example.com', 7);
        $this->service->addEmail($this->memberId, 'other-parent@example.com', 8);

        $this->assertSame(['sibling@example.com', 'other-parent@example.com'], $recipients);
    }

    public function testAddingTheSameAddressTwiceReusesTheExistingRow(): void
    {
        $recipients = [];
        // Only the first add sends — the second is within the cooldown.
        $this->recordRecipients($this->once(), $recipients);

        $first = $this->service->addEmail($this->memberId, 'dup@example.com', null)->row;
        $second = $this->service->addEmail($this->memberId, 'dup@example.com', null)->row;

        $this->assertSame(['dup@example.com'], $recipients);
        $this->assertSame($first->id, $second->id);
        $this->assertCount(1, $this->repository->findByMember($this->memberId));
    }

    /**
     * A confirmation-send failure (e.g. no SMTP configured) must still
     * create the row — "Renvoyer" lets the member retry — but must also
     * leave a diagnosable trace, since previously the only visible symptom
     * was a generic flash message with no way to tell a real bug from a
     * misconfigured mail transport.
     */
    public function testAddEmailJournalsTheReasonWhenConfirmationSendFails(): void
    {
        $this->mailService->method('send')->willThrowException(new \Core\Mail\MailException('SMTP connect() failed: someone@example.com refused'));

        $this->expectException(\Core\Mail\MailException::class);
        try {
            $this->service->addEmail($this->memberId, 'someone@example.com', 7);
        } finally {
            // The row is kept even though the send failed.
            $this->assertCount(1, $this->repository->findByMember($this->memberId));

            $stmt = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'member_email_confirmation_send_failed'");
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $this->assertCount(1, $rows);
            $context = json_decode($rows[0]['context'], true);
            $this->assertSame($this->memberId, $context['member_id']);
            $this->assertArrayHasKey('member_email_id', $context);
            $this->assertStringContainsString('SMTP connect() failed', $context['error']);
            // The address itself must never end up in the journal.
            $this->assertStringNotContainsString('someone@example.com', $context['error']);
            $this->assertSame(7, (int) $rows[0]['user_account_id']);
            // Nothing resends the confirmation: `error` (issue #1450).
            $this->assertSame('error', $rows[0]['level']);
        }
    }

    /**
     * The address is added once its row is written: a failed confirmation
     * does not undo that, so the journal says it under the name an audit
     * of added addresses would filter on (issue #587).
     */
    public function testAnAddressWhoseConfirmationFailsIsStillJournalledAsAdded(): void
    {
        $this->mailService->method('send')->willThrowException(new \Core\Mail\MailException('SMTP connect() failed'));

        try {
            $this->service->addEmail($this->memberId, 'someone@example.com', 7);
            $this->fail('the send failure is still rethrown');
        } catch (\Core\Mail\MailException) {
            // Expected: the controller tells the member to retry with « Renvoyer ».
        }

        $rows = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'member_email_added'")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $context = json_decode($rows[0]['context'], true);
        $this->assertSame($this->memberId, $context['member_id']);
        $this->assertSame($this->repository->findByMember($this->memberId)[0]->id, $context['member_email_id']);
        $this->assertSame(7, (int) $rows[0]['user_account_id']);
    }

    // --- confirmEmail() (48h expiry, single-use, hashed storage) ---

    public function testConfirmEmailWithCorrectTokenMarksValid(): void
    {
        $rawToken = $this->addPendingRowAndCaptureToken('confirm@example.com');

        $result = $this->service->confirmEmail($this->lastRowId, $rawToken);

        $this->assertTrue($result);
        $row = $this->repository->findById($this->lastRowId);
        $this->assertTrue($row->isValid());
        $this->assertNotNull($row->confirmedAt);
    }

    public function testConfirmEmailFailsWithWrongToken(): void
    {
        $this->addPendingRowAndCaptureToken('wrongtoken@example.com');

        $this->assertFalse($this->service->confirmEmail($this->lastRowId, 'not-the-right-token'));
        $this->assertTrue($this->repository->findById($this->lastRowId)->isPending());
    }

    public function testConfirmEmailFailsWhenExpired(): void
    {
        $rawToken = $this->addPendingRowAndCaptureToken('expired@example.com');
        $this->pdo->prepare('UPDATE member_emails SET confirmation_expires_at = ? WHERE id = ?')
            ->execute(['2000-01-01 00:00:00', $this->lastRowId]);

        $this->assertFalse($this->service->confirmEmail($this->lastRowId, $rawToken));
    }

    public function testConfirmEmailIsSingleUse(): void
    {
        $rawToken = $this->addPendingRowAndCaptureToken('singleuse@example.com');

        $this->assertTrue($this->service->confirmEmail($this->lastRowId, $rawToken));
        // Same token, second click — hash was cleared by markValid(), so this must fail gracefully.
        $this->assertFalse($this->service->confirmEmail($this->lastRowId, $rawToken));
    }

    public function testConfirmEmailFailsGracefullyForAnUnknownId(): void
    {
        $this->assertFalse($this->service->confirmEmail(999999, 'whatever'));
    }

    // --- canConfirmEmail() — the GET confirm page's read-only check ---

    public function testCanConfirmEmailNeverConsumesTheToken(): void
    {
        $rawToken = $this->addPendingRowAndCaptureToken('precheck@example.com');

        // A mail scanner may hit the GET page any number of times — the
        // token must survive every one of them, then still confirm.
        $this->assertTrue($this->service->canConfirmEmail($this->lastRowId, $rawToken));
        $this->assertTrue($this->service->canConfirmEmail($this->lastRowId, $rawToken));
        $this->assertTrue($this->repository->findById($this->lastRowId)->isPending());

        $this->assertTrue($this->service->confirmEmail($this->lastRowId, $rawToken));
    }

    public function testCanConfirmEmailRejectsAWrongTokenWithoutMutating(): void
    {
        $this->addPendingRowAndCaptureToken('precheckwrong@example.com');

        $this->assertFalse($this->service->canConfirmEmail($this->lastRowId, 'not-the-right-token'));
        $this->assertTrue($this->repository->findById($this->lastRowId)->isPending());
    }

    public function testCanConfirmEmailIsFalseOnceConfirmed(): void
    {
        $rawToken = $this->addPendingRowAndCaptureToken('precheckused@example.com');
        $this->service->confirmEmail($this->lastRowId, $rawToken);

        $this->assertFalse($this->service->canConfirmEmail($this->lastRowId, $rawToken));
    }

    // --- resendConfirmation() (5 min cooldown, enforced server-side) ---

    public function testResendConfirmationRejectedWithinCooldown(): void
    {
        $row = $this->service->addEmail($this->memberId, 'cooldown@example.com', null)->row;

        $this->expectException(MemberEmailException::class);
        $this->service->resendConfirmation($this->memberId, $row->id, null);
    }

    public function testResendConfirmationAllowedAfterCooldownElapses(): void
    {
        $row = $this->service->addEmail($this->memberId, 'aftercooldown@example.com', null)->row;
        $this->pdo->prepare('UPDATE member_emails SET last_confirmation_sent_at = ? WHERE id = ?')
            ->execute([(new \DateTimeImmutable('-6 minutes'))->format('Y-m-d H:i:s'), $row->id]);

        $recipients = [];
        $this->recordRecipients($this->once(), $recipients);
        $updated = $this->service->resendConfirmation($this->memberId, $row->id, null);

        // A resend goes to the address being confirmed, not to whoever
        // asked for it.
        $this->assertSame(['aftercooldown@example.com'], $recipients);

        // The resend succeeded (no exception) and restarted its own
        // cooldown — confirms this is a fresh send, not a rejected one.
        $this->assertGreaterThan(0, $this->service->resendCooldownRemainingMinutes($updated));
    }

    public function testResendConfirmationRejectsAnotherMembersRow(): void
    {
        $row = $this->service->addEmail($this->memberId, 'notyours@example.com', null)->row;
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK2')");
        $otherMemberId = (int) $this->pdo->lastInsertId();

        $this->expectException(MemberEmailException::class);
        $this->service->resendConfirmation($otherMemberId, $row->id, null);
    }

    // --- deleteEmail() (never for the Desk-sourced row) ---

    public function testDeleteEmailRemovesAPendingRow(): void
    {
        $row = $this->service->addEmail($this->memberId, 'todelete@example.com', null)->row;

        $this->service->deleteEmail($this->memberId, $row->id, null);

        $this->assertNull($this->repository->findById($row->id));
    }

    public function testDeleteEmailRefusesADeskSourcedRow(): void
    {
        $deskRow = $this->repository->findOrCreateDeskOverride($this->memberId, 'desk@example.com');

        $this->expectException(MemberEmailException::class);
        $this->service->deleteEmail($this->memberId, $deskRow->id, null);
    }

    // --- reactivateEmail() (straight back to valid, no reconfirmation — works for desk rows too) ---

    public function testReactivateEmailFlipsInactiveBackToValidWithoutReconfirmation(): void
    {
        $row = $this->service->addEmail($this->memberId, 'reactivate@example.com', null)->row;
        $this->repository->markInactive($row->id);

        $reactivated = $this->service->reactivateEmail($this->memberId, $row->id, null);

        $this->assertTrue($reactivated->isValid());
    }

    public function testReactivationRestoresTheAddressForEveryMemberButLeavesPendingRowsAlone(): void
    {
        $address = 'shared@example.com';
        $first = $this->repository->create($this->memberId, $address, 'manual', 'inactive', null, null);
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_SHARED')");
        $secondMember = (int) $this->pdo->lastInsertId();
        $second = $this->repository->create($secondMember, $address, 'desk', 'inactive', null, null);
        $other = $this->repository->create($secondMember, 'other@example.com', 'manual', 'inactive', null, null);
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_PENDING')");
        $pending = $this->repository->create(
            (int) $this->pdo->lastInsertId(), $address, 'manual', 'pending', null, null
        );

        $this->service->reactivateEmail($this->memberId, $first, null);

        $this->assertTrue($this->repository->findById($second)->isValid());
        $this->assertTrue($this->repository->findById($other)->isInactive());
        $this->assertTrue($this->repository->findById($pending)->isPending());
    }

    public function testReactivateEmailWorksForADeskSourcedRow(): void
    {
        $deskRow = $this->repository->findOrCreateDeskOverride($this->memberId, 'desk-reactivate@example.com');
        $this->repository->markInactive($deskRow->id);

        $reactivated = $this->service->reactivateEmail($this->memberId, $deskRow->id, null);

        $this->assertTrue($reactivated->isValid());
    }

    public function testReactivateEmailRejectsAnAlreadyValidRow(): void
    {
        $row = $this->service->addEmail($this->memberId, 'alreadyvalid@example.com', null)->row;
        $this->repository->markValid($row->id);

        $this->expectException(MemberEmailException::class);
        $this->service->reactivateEmail($this->memberId, $row->id, null);
    }

    // --- resolveValidAddressesForMassMail() (Desk lazy override + secondary) ---

    public function testResolveValidAddressesIncludesDeskAndValidSecondary(): void
    {
        $row = $this->service->addEmail($this->memberId, 'secondary@example.com', null)->row;
        $this->repository->markValid($row->id);

        $addresses = $this->service->resolveValidAddressesForMassMail($this->memberId, 'desk@example.com');

        $emails = array_map(fn(MemberEmail $e) => $e->email, $addresses);
        $this->assertContains('desk@example.com', $emails);
        $this->assertContains('secondary@example.com', $emails);
        $this->assertCount(2, $addresses);
    }

    public function testResolveValidAddressesExcludesPendingAndInactiveSecondary(): void
    {
        $pending = $this->service->addEmail($this->memberId, 'stillpending@example.com', null)->row;
        $inactiveRow = $this->service->addEmail($this->memberId, 'wasactive@example.com', null)->row;
        $this->repository->markValid($inactiveRow->id);
        $this->repository->markInactive($inactiveRow->id);

        $addresses = $this->service->resolveValidAddressesForMassMail($this->memberId, null);

        $this->assertSame([], $addresses);
    }

    public function testResolveValidAddressesExcludesAnUnsubscribedDeskAddress(): void
    {
        $deskRow = $this->repository->findOrCreateDeskOverride($this->memberId, 'unsubscribed-desk@example.com');
        $this->repository->markInactive($deskRow->id);

        $addresses = $this->service->resolveValidAddressesForMassMail($this->memberId, 'unsubscribed-desk@example.com');

        $this->assertSame([], $addresses);
    }

    // --- group-mail notifications leave login validity unchanged ---

    public function testUnsubscribeKeepsTheAddressValidForLogin(): void
    {
        $row = $this->service->addEmail($this->memberId, 'tounsub@example.com', null)->row;
        $this->repository->markValid($row->id);

        $this->service->unsubscribe($row->email);

        $this->assertTrue($this->repository->findById($row->id)->isValid());
    }

    public function testUnsubscribeCanDeferItsNotificationUntilTheOwningTransactionCommits(): void
    {
        $row = $this->repository->create($this->memberId, 'defer@example.com', 'manual', 'valid', null, null);
        $sent = 0;
        $this->mailService->expects($this->once())->method('send')
            ->with($this->identicalTo('defer@example.com'))->willReturnCallback(
                function (string $to) use (&$sent): void {
                    $this->assertSame('defer@example.com', $to);
                    $sent++;
                }
            );
        $notify = null;
        $this->pdo->beginTransaction();
        $this->service->unsubscribe('defer@example.com', static function (callable $callback) use (&$notify): void {
            $notify = $callback;
        });
        $this->assertSame(0, $sent);
        $this->assertNotNull($notify);
        $this->assertTrue($this->repository->findById($row)->isValid());
        $this->pdo->commit();
        $notify();
        $this->assertSame(1, $sent);
    }

    public function testAnExternalAddressReceivesOnlyItsOwnConfirmation(): void
    {
        $this->createStaffDuSectionWithEmail('staffdu@example.com');
        $this->mailService->expects($this->once())->method('send')->with('external@example.com');
        $this->service->unsubscribe('external@example.com');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unprovenAddressStatuses')]
    public function testUnsubscribeDoesNotDiscloseAnUnprovenMemberLink(string $status): void
    {
        $this->createStaffDuSectionWithEmail('staffdu@example.com');
        $year = (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $this->insertNotificationProfile($this->memberId, $year, 'Confidentiel', 'desk@example.com');
        $rowId = $this->repository->create($this->memberId, 'unproven@example.com', 'manual', $status, null, null);
        // A legacy valid status without a confirmation stamp is not proof.
        $this->pdo->prepare('UPDATE member_emails SET confirmed_at = NULL WHERE id = ?')->execute([$rowId]);
        $messages = [];
        $this->mailService->method('send')->willReturnCallback(
            static function (string $to, string $subject, string $bodyHtml, ?string $bodyText) use (&$messages): void {
                $messages[$to] = $bodyHtml . $bodyText;
            }
        );

        $this->service->unsubscribe('unproven@example.com');

        $this->assertSame(['unproven@example.com'], array_keys($messages));
        $this->assertStringNotContainsString('Confidentiel', $messages['unproven@example.com']);
    }

    public static function unprovenAddressStatuses(): iterable
    {
        yield 'awaiting confirmation' => ['pending'];
        yield 'no recorded proof' => ['valid'];
        yield 'inactive without confirmation' => ['inactive'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deskNotificationAddresses')]
    public function testUnsubscribeUsesOnlyCurrentDeskLinksForNotifications(?string $deskEmail, bool $linked): void
    {
        $this->createStaffDuSectionWithEmail('staffdu@example.com');
        $year = (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        if ($deskEmail !== null) {
            $this->insertNotificationProfile($this->memberId, $year, 'Concerné', $deskEmail);
        }
        $this->repository->findOrCreateDeskOverride($this->memberId, 'previous@example.com');
        $messages = [];
        $this->mailService->method('send')->willReturnCallback(
            static function (string $to, string $subject, string $html, ?string $text) use (&$messages): void {
                $messages[$to] = [str_contains($html, 'Concerné Dupont'), str_contains($text ?? '', 'Concerné Dupont')];
            }
        );

        $this->service->unsubscribe('previous@example.com');

        $expected = $linked
            ? ['staffdu@example.com' => [true, true], 'previous@example.com' => [true, true]]
            : ['previous@example.com' => [false, false]];
        $this->assertSame($expected, $messages);
    }

    public static function deskNotificationAddresses(): iterable
    {
        yield 'current Desk address' => ['previous@example.com', true];
        yield 'Desk address changed' => ['current@example.com', false];
        yield 'no public-year profile' => [null, false];
    }

    public function testUnsubscribeNamesOnlyTheProvenLinksSharingAMailbox(): void
    {
        $this->createStaffDuSectionWithEmail('staffdu@example.com');
        $year = (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $this->insertNotificationProfile($this->memberId, $year, 'Confirmé', 'desk@example.com');
        $confirmedId = $this->repository->create($this->memberId, 'shared@example.com', 'manual', 'pending', null, null);
        $this->repository->markValid($confirmedId);
        $this->repository->markInactive($confirmedId);
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('UNPROVEN')");
        $otherId = (int) $this->pdo->lastInsertId();
        $this->insertNotificationProfile($otherId, $year, 'Confidentiel', 'other-desk@example.com');
        $pendingId = $this->repository->create($otherId, 'shared@example.com', 'manual', 'pending', null, null);
        $messages = [];
        $this->mailService->expects($this->exactly(2))->method('send')->willReturnCallback(
            static function (string $to, string $subject, string $bodyHtml, ?string $bodyText) use (&$messages): void {
                $messages[$to] = $bodyHtml . $bodyText;
            }
        );

        $this->service->unsubscribe('shared@example.com');

        $this->assertEqualsCanonicalizing(['staffdu@example.com', 'shared@example.com'], array_keys($messages));
        foreach ($messages as $body) {
            $this->assertStringContainsString('Confirmé Dupont', $body);
            $this->assertStringNotContainsString('Confidentiel', $body);
        }
        $this->assertTrue($this->repository->findById($confirmedId)->isInactive());
        $this->assertTrue($this->repository->findById($pendingId)->isPending());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notificationLinkOrigins')]
    public function testUnsubscribeUsesThePublicYearBeforeTheAnnualSwitch(bool $deskOnly): void
    {
        $this->createStaffDuSectionWithEmail('staffdu@example.com');
        $years = new ScoutYearService($this->pdo);
        $calendar = $years->getCurrentYear();
        $start = (int) $calendar['label'];
        $publicId = $years->ensureYear(($start - 1) . '-' . $start);
        $this->settingService->setInternal('current_scout_year_id', (string) $publicId);
        $this->insertNotificationProfile($this->memberId, $publicId, 'Actuel', 'public@example.com');
        $this->insertNotificationProfile($this->memberId, $calendar['id'], 'Futur', 'future@example.com');
        if (!$deskOnly) {
            $rowId = $this->repository->create($this->memberId, 'public@example.com', 'manual', 'pending', null, null);
            $this->repository->markValid($rowId);
        }
        $messages = [];
        $this->mailService->method('send')->willReturnCallback(
            static function (string $to, string $subject, string $bodyHtml, ?string $bodyText) use (&$messages): void {
                $messages[$to] = $bodyHtml . $bodyText;
            }
        );

        $this->service->unsubscribe('public@example.com');

        $this->assertEqualsCanonicalizing(['staffdu@example.com', 'public@example.com'], array_keys($messages));
        foreach ($messages as $body) {
            $this->assertStringContainsString('Actuel Dupont', $body);
            $this->assertStringNotContainsString('Futur', $body);
            $this->assertStringNotContainsString('ne peut plus', $body);
        }
        $this->assertStringContainsString('Rétablir les e-mails groupés', $messages['public@example.com']);
    }

    public static function notificationLinkOrigins(): iterable
    {
        yield 'Desk before lazy override' => [true];
        yield 'confirmed secondary address' => [false];
    }

    private function insertNotificationProfile(int $memberId, int $year, string $firstName, string $deskEmail): void
    {
        $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted,
            last_name_encrypted, email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)')->execute([
                $memberId, $year,
                $this->encryption->encrypt($firstName, 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                $this->encryption->encrypt($deskEmail, 'member_years.email'),
                $this->encryption->blindIndex($deskEmail, 'email'),
            ]);
    }

    /**
     * Module addendum: on unsubscribe, a notification is sent to the
     * Staff d'U section's configured address AND a confirmation is sent
     * to the unsubscribed address itself, each listing the affected
     * member(s) by full name.
     */
    public function testUnsubscribeSendsStaffduNotificationAndConfirmationListingMemberNames(): void
    {
        $this->createStaffDuSectionWithEmail('staffdu@example.com');
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $scoutYearId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$this->memberId, $scoutYearId, $this->encryption->encrypt('Jean', 'member_years.first_name'), $this->encryption->encrypt('Dupont', 'member_years.last_name')]);

        $row = $this->service->addEmail($this->memberId, 'notify@example.com', null)->row;
        $this->repository->markValid($row->id);

        $recipients = [];
        $this->mailService->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function (...$args) use (&$recipients): void {
                $recipients[] = $args[0];
            });

        $this->service->unsubscribe($row->email);

        $this->assertContains('staffdu@example.com', $recipients);
        $this->assertContains('notify@example.com', $recipients);
    }

    /**
     * The Staff d'U notice is best-effort: a transport that refuses it must
     * neither undo the unsubscribe nor keep the address from receiving its
     * own confirmation, which is attempted right after.
     */
    public function testARefusedStaffduNoticeStillSendsTheConfirmation(): void
    {
        $this->createStaffDuSectionWithEmail('staffdu@example.com');
        $row = $this->repository->create($this->memberId, 'refused-staff@example.com', 'manual', 'valid', null, null);
        $recipients = [];
        $this->mailService->expects($this->exactly(2))->method('send')->willReturnCallback(
            function (...$arguments) use (&$recipients): void {
                $recipients[] = (string) $arguments[0];
                if ($arguments[0] === 'staffdu@example.com') {
                    throw new \Core\Mail\MailException('SMTP Error: data not accepted.');
                }
            }
        );

        $this->service->unsubscribe('refused-staff@example.com');

        $this->assertSame(['staffdu@example.com', 'refused-staff@example.com'], $recipients);
        $this->assertSame(1, $this->countUnsubscribedJournalRows($row));
        $this->assertTrue($this->repository->findById($row)->isValid());
    }

    /**
     * The confirmation to the address is the last send: its failure is
     * swallowed so the unsubscribe the link asked for still stands.
     */
    public function testARefusedConfirmationDoesNotUndoTheUnsubscribe(): void
    {
        $row = $this->repository->create($this->memberId, 'refused-own@example.com', 'manual', 'valid', null, null);
        $this->mailService->expects($this->once())->method('send')
            ->with($this->identicalTo('refused-own@example.com'))
            ->willThrowException(new \Core\Mail\MailException('SMTP connect() failed.'));

        $this->service->unsubscribe('refused-own@example.com');

        $this->assertSame(1, $this->countUnsubscribedJournalRows($row));
        $this->assertTrue($this->repository->findById($row)->isValid());
    }

    private function countUnsubscribedJournalRows(int $memberEmailId): int
    {
        $rows = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'member_email_unsubscribed'")
            ->fetchAll(\PDO::FETCH_COLUMN);

        return count(array_filter(
            $rows,
            static fn(string $context): bool => (json_decode($context, true)['member_email_id'] ?? null)
                === $memberEmailId
        ));
    }

    public function testAFreeDeskAddressNotYetMaterializedStillNotifiesItsMembersAndStaff(): void
    {
        $this->createStaffDuSectionWithEmail('staffdu@example.com');
        $year = (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted,
            last_name_encrypted, email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)')->execute([
                $this->memberId, $year,
                $this->encryption->encrypt('Jean', 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                $this->encryption->encrypt('desk-only@example.com', 'member_years.email'),
                $this->encryption->blindIndex('desk-only@example.com', 'email'),
            ]);
        $this->assertSame([], $this->repository->findAllByEmail('desk-only@example.com'));
        $recipients = [];
        $this->recordRecipients($this->exactly(2), $recipients);
        $this->service->unsubscribe('desk-only@example.com');
        $this->assertEqualsCanonicalizing(['staffdu@example.com', 'desk-only@example.com'], $recipients);
        $this->assertSame([], $this->repository->findAllByEmail('desk-only@example.com'));
    }

    /**
     * The same address can legitimately be linked to several members
     * (e.g. a parent's address added to more than one child) —
     * unsubscribing must apply to the address itself, not just the one
     * member profile the triggering send happened to be tied to.
     */
    public function testUnsubscribeKeepsEverySharedAddressValid(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK2')");
        $otherMemberId = (int) $this->pdo->lastInsertId();

        $row1 = $this->service->addEmail($this->memberId, 'shared@example.com', null)->row;
        $this->repository->markValid($row1->id);
        $row2 = $this->service->addEmail($otherMemberId, 'shared@example.com', null)->row;
        $this->repository->markValid($row2->id);

        $this->service->unsubscribe($row1->email);

        $this->assertTrue($this->repository->findById($row1->id)->isValid());
        $this->assertTrue($this->repository->findById($row2->id)->isValid());
    }

    public function testUnsubscribePreservesLoginForADeskSourcedAddress(): void
    {
        $deskRow = $this->repository->findOrCreateDeskOverride($this->memberId, 'desk-login@example.com');
        $this->assertFalse($this->repository->isBlindIndexInactiveForMember($this->memberId, $this->encryption->blindIndex('desk-login@example.com', 'email')));

        $this->service->unsubscribe($deskRow->email);

        $this->assertFalse($this->repository->isBlindIndexInactiveForMember($this->memberId, $this->encryption->blindIndex('desk-login@example.com', 'email')));
    }

    // --- listForMember() (Desk row synthesis) ---

    public function testListForMemberSynthesizesAnAlwaysValidDeskRowWhenNeverOverridden(): void
    {
        $rows = $this->service->listForMember($this->memberId, 'live-desk@example.com');

        $this->assertCount(1, $rows);
        $this->assertSame('live-desk@example.com', $rows[0]->email);
        $this->assertTrue($rows[0]->isValid());
        $this->assertSame(MemberEmail::SOURCE_DESK, $rows[0]->source);
    }

    public function testListForMemberReflectsARealDeskOverrideRowsStatus(): void
    {
        $deskRow = $this->repository->findOrCreateDeskOverride($this->memberId, 'overridden-desk@example.com');
        $this->repository->markInactive($deskRow->id);

        $rows = $this->service->listForMember($this->memberId, 'overridden-desk@example.com');

        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->isInactive());
    }

    public function testListForMemberIncludesManualRowsAfterTheDeskRow(): void
    {
        $this->service->addEmail($this->memberId, 'manual@example.com', null);

        $rows = $this->service->listForMember($this->memberId, 'desk@example.com');

        $this->assertCount(2, $rows);
        $this->assertSame(MemberEmail::SOURCE_DESK, $rows[0]->source);
        $this->assertSame('manual@example.com', $rows[1]->email);
    }

    // ── addresses that bounce (roadmap IT-05) ─────────────────────────

    private function blockAddress(string $email): int
    {
        $now = new \DateTimeImmutable('2026-09-19 10:00:00');
        // The unit wrote to this address first — a bounce for one it
        // never wrote to is refused (see `mail_send_receipts`) — and the
        // address is one the site holds, since a receipt is stamped for
        // no other kind.
        DatabaseTestHelper::markAddressOnFile($this->pdo, $email);
        $this->bounceStates->recordSend($email, $now->modify('-1 hour'));
        $state = $this->bounceStates->record(
            $email,
            BounceCategory::NoSuchAddress,
            BounceSeverity::Permanent,
            '5.1.1',
            $now,
            [$this->bounceStates->markerFor($email, $now)]
        );
        self::assertNotNull($state);
        $this->bounceStates->block($state->id, $now);

        return $state->id;
    }

    /**
     * **The point of the whole chantier, in one assertion.** An address
     * the far end has refused twice is one every further message damages
     * the unit's reputation with, so it stops being resolved for a
     * mailing — while staying `valid`, because the member never asked for
     * anything to change (D19).
     */
    public function testABlockedAddressIsNotResolvedForAMailing(): void
    {
        $this->repository->create(
            $this->memberId, 'rebond@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('rebond@example.com');

        $addresses = $this->service->resolveValidAddressesForMassMail($this->memberId, null);

        $this->assertSame(
            [],
            array_map(static fn(MemberEmail $row): string => $row->email, $addresses)
        );
    }

    public function testTheOtherAddressesOfTheSameMemberAreUnaffected(): void
    {
        $this->repository->create(
            $this->memberId, 'rebond@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $this->repository->create(
            $this->memberId, 'bonne@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('rebond@example.com');

        $addresses = $this->service->resolveValidAddressesForMassMail($this->memberId, null);

        $this->assertSame(
            ['bonne@example.com'],
            array_map(static fn(MemberEmail $row): string => $row->email, $addresses)
        );
    }

    /**
     * A block is the SITE's decision and leaves `status` alone — the
     * three values of that column record the member's decisions, and
     * folding an automatic block into them would lose the why (D19).
     */
    public function testABlockedAddressKeepsTheStatusTheMemberChose(): void
    {
        $id = $this->repository->create(
            $this->memberId, 'rebond@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('rebond@example.com');

        $this->assertSame(MemberEmail::STATUS_VALID, $this->repository->findById($id)?->status);
    }

    public function testTheMemberSeesWhyTheirAddressStopped(): void
    {
        $id = $this->repository->create(
            $this->memberId, 'rebond@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('rebond@example.com');

        $row = $this->repository->findById($id);
        $this->assertNotNull($row);

        $state = $this->service->bounceFor($row);
        $this->assertSame(BounceCategory::NoSuchAddress, $state?->category);
        $this->assertTrue($state?->isBlocked());
    }

    public function testAnAddressThatNeverBouncedSaysNothingAtAll(): void
    {
        $id = $this->repository->create(
            $this->memberId, 'bonne@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $row = $this->repository->findById($id);
        $this->assertNotNull($row);

        $this->assertNull($this->service->bounceFor($row));
    }

    /** D19: the site placed this block, so the person it inconveniences may lift it. */
    public function testTheMemberLiftsTheBlockAndIsWrittenToAgain(): void
    {
        $id = $this->repository->create(
            $this->memberId, 'rebond@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('rebond@example.com');

        $this->assertTrue($this->service->unblockBounce($this->memberId, $id));

        $addresses = $this->service->resolveValidAddressesForMassMail($this->memberId, null);
        $this->assertSame(
            ['rebond@example.com'],
            array_map(static fn(MemberEmail $row): string => $row->email, $addresses)
        );
    }

    /**
     * **Lifting nothing answers false**, so the page can say so instead of
     * reporting a success over a no-op.
     *
     * Every way of getting here is ordinary: a double-submit, a
     * back-button resubmit (the CSRF token is not consumed on use), a
     * second guardian's stale tab, or a super-admin who lifted the block
     * first. The admin path already asked this question of
     * `BounceService::unblock()`; this one used to discard the answer and
     * flash « Adresse réactivée » regardless.
     */
    public function testLiftingABlockThatIsNoLongerThereAnswersFalse(): void
    {
        $id = $this->repository->create(
            $this->memberId, 'rebond@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('rebond@example.com');

        $this->assertTrue($this->service->unblockBounce($this->memberId, $id), 'the first one lifts it.');
        $this->assertFalse(
            $this->service->unblockBounce($this->memberId, $id),
            'and the second has nothing left to lift.'
        );
    }

    /**
     * An address that never bounced has no state at all — a direct POST,
     * or a row whose bounce was forgotten when a message got through.
     */
    public function testLiftingABlockOnAnAddressThatNeverBouncedAnswersFalse(): void
    {
        $id = $this->repository->create(
            $this->memberId, 'jamais@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );

        $this->assertFalse($this->service->unblockBounce($this->memberId, $id));
    }

    /**
     * The existing ownership guard, unchanged: this reaches nothing a
     * member could not already reach. A second member's address is
     * refused even though the block itself belongs to no member in
     * particular.
     */
    public function testAMemberCannotLiftTheBlockOnSomebodyElsesAddress(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK2')");
        $otherMemberId = (int) $this->pdo->lastInsertId();
        $id = $this->repository->create(
            $otherMemberId, 'autre@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('autre@example.com');

        $this->expectException(\Core\Member\MemberEmailException::class);
        $this->service->unblockBounce($this->memberId, $id);
    }

    /**
     * **Ownership is not control.** `addEmail()` accepts any
     * syntactically valid address as a `pending` row — that is what
     * claiming an address IS — and the unique index on `member_emails`
     * is per member, so naming one that already belongs to somebody else
     * succeeds. The bounce state, though, is keyed by the address's
     * blind index and belongs to the mailbox: were it answered here, one
     * member would read another's bounce category and dates off their
     * own page, having proven nothing.
     */
    public function testAnUnconfirmedClaimOnSomebodyElsesAddressIsToldNothingAboutIt(): void
    {
        $this->addPendingRowAndCaptureToken('voisin@example.com');
        $this->blockAddress('voisin@example.com');

        $row = $this->repository->findById($this->lastRowId);
        $this->assertNotNull($row);
        $this->assertTrue($row->isPending());

        $this->assertNull($this->service->bounceFor($row));
    }

    /**
     * And the same claim cannot LIFT that block — the half that matters,
     * since lifting it puts the unit back to writing at a mailbox that
     * refuses it, which is the reputation damage this whole chantier
     * exists to stop.
     */
    public function testAnUnconfirmedClaimCannotLiftTheBlockOnThatAddress(): void
    {
        $this->addPendingRowAndCaptureToken('voisin@example.com');
        $this->blockAddress('voisin@example.com');

        try {
            $this->service->unblockBounce($this->memberId, $this->lastRowId);
            $this->fail('An unconfirmed row must not reach the bounce state of the address it names.');
        } catch (\Core\Member\MemberEmailException $e) {
            // Deliberately indistinguishable from an id belonging to
            // nobody: naming the real reason would confirm, to whoever
            // asked, that the address is known here and suspended.
            $this->assertSame('Adresse introuvable.', $e->getMessage());
        }

        $this->assertTrue($this->bounceStates->find('voisin@example.com')?->isBlocked());
    }

    /**
     * The other side of that guard, and the reason it tests `confirmedAt`
     * rather than the status: once the link has been followed the member
     * has shown they read this mailbox, and self-service works exactly as
     * before.
     */
    public function testConfirmingTheAddressGivesTheMemberTheirButtonBack(): void
    {
        $rawToken = $this->addPendingRowAndCaptureToken('voisin@example.com');
        $this->blockAddress('voisin@example.com');
        $this->assertTrue($this->service->confirmEmail($this->lastRowId, $rawToken));

        $row = $this->repository->findById($this->lastRowId);
        $this->assertNotNull($row);
        $this->assertNotNull($this->service->bounceFor($row));

        $this->service->unblockBounce($this->memberId, $this->lastRowId);

        $this->assertFalse($this->bounceStates->find('voisin@example.com')?->isBlocked());
    }

    // --- issue #1531: the people who can already sign in are told ---

    /** @var list<string> */
    private array $alertRecipients = [];

    /**
     * Alerts go out through their own mail double, so a test can tell the
     * confirmation (to the new address) from the alerts (to everyone else).
     */
    private function withSecurityAlerts(bool $budgeted = false): \Core\Security\UserAccountRepository
    {
        $this->alertRecipients = [];
        $alertMail = $this->createStub(MailService::class);
        $alertMail->method('send')->willReturnCallback(function (string $to): void {
            $this->alertRecipients[] = $to;
        });
        $users = new \Core\Security\UserAccountRepository($this->pdo, $this->encryption);
        $this->service->setSecurityAlerts(new \Core\Security\AccountSecurityAlertService(
            $users,
            $alertMail,
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, \Tests\TestTwig::create()),
            'Test Unité',
            'https://example.test',
            new JournalService(new JournalRepository($this->pdo))
        ), $budgeted ? new \Core\Member\MemberEmailAlertLogRepository($this->pdo) : null);

        return $users;
    }

    private function withDeskAddressAndASecondParent(): void
    {
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
                . "VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)"
        );
        $this->insertNotificationProfile($this->memberId, (int) $this->pdo->lastInsertId(), 'Léa', 'Desk@Example.com');
        $secondParent = $this->repository->create(
            $this->memberId, 'parent2@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_PENDING,
            null, null
        );
        $this->repository->markValid($secondParent);
    }

    public function testAddingAnAddressTellsTheMembersCurrentAddressesAndTheActor(): void
    {
        $users = $this->withSecurityAlerts();
        $this->withDeskAddressAndASecondParent();
        $actor = $users->create('desk@example.com');
        $confirmations = [];
        $this->recordRecipients($this->once(), $confirmations);

        $this->service->addEmail($this->memberId, 'Nouvelle@Example.com', $actor->id);

        $this->assertSame(['nouvelle@example.com'], $confirmations, 'the confirmation goes to the new address only');
        $this->assertSame(['desk@example.com', 'parent2@example.com'], $this->alertRecipients);
        $this->assertNotContains('nouvelle@example.com', $this->alertRecipients);
    }

    /**
     * Under a temporary member addition (SECURITY.md §32) the admin who
     * acts is not one of the member's addresses: they are told too.
     */
    public function testAnActorWhoIsNotOneOfTheMembersAddressesIsToldToo(): void
    {
        $users = $this->withSecurityAlerts();
        $this->withDeskAddressAndASecondParent();
        $admin = $users->create('chef-unite@example.com');
        $this->mailService->method('send');

        $this->service->addEmail($this->memberId, 'nouvelle@example.com', $admin->id);

        $this->assertSame(
            ['desk@example.com', 'parent2@example.com', 'chef-unite@example.com'],
            $this->alertRecipients
        );
    }

    public function testAddingAnAddressIsJournaledAtSecurityLevel(): void
    {
        $this->mailService->method('send');

        $this->service->addEmail($this->memberId, 'someone@example.com', 7);

        $level = $this->pdo->query("SELECT level FROM event_log WHERE event_type = 'member_email_added'")
            ->fetchColumn();
        $this->assertSame('security', $level);
    }

    /**
     * Confirmed from the link, nobody signed in: the member's addresses
     * hear that the new one now signs in with the member's access — not
     * the new address itself, which is the one being reported.
     */
    public function testConfirmingAnAddressTellsTheOtherCurrentAddressesAndIsJournaledAtSecurityLevel(): void
    {
        $this->withSecurityAlerts();
        $this->withDeskAddressAndASecondParent();
        $rawToken = $this->addPendingRowAndCaptureToken('nouvelle@example.com');

        $this->assertTrue($this->service->confirmEmail($this->lastRowId, $rawToken));

        $this->assertSame(['desk@example.com', 'parent2@example.com'], $this->alertRecipients);
        $level = $this->pdo->query("SELECT level FROM event_log WHERE event_type = 'member_email_confirmed'")
            ->fetchColumn();
        $this->assertSame('security', $level);
    }

    public function testAFailedConfirmationTellsNobody(): void
    {
        $this->withSecurityAlerts();
        $this->withDeskAddressAndASecondParent();
        $this->addPendingRowAndCaptureToken('nouvelle@example.com');

        $this->assertFalse($this->service->confirmEmail($this->lastRowId, 'wrong'));

        $this->assertSame([], $this->alertRecipients);
    }

    /**
     * Reactivating gives the address its login back on EVERY member it was
     * inactive on: the current addresses of each of them are told, each
     * once, plus the account that acted — never the reactivated address,
     * nor the members it was never inactive on — and the journal says it
     * at `security`.
     */
    public function testReactivatingTellsEveryAffectedMembersCurrentAddressesOnce(): void
    {
        $users = $this->withSecurityAlerts();
        $this->withDeskAddressAndASecondParent();
        $year = (int) $this->pdo->query("SELECT id FROM scout_years WHERE label = '2025-2026'")->fetchColumn();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_SIBLING')");
        $sibling = (int) $this->pdo->lastInsertId();
        $this->insertNotificationProfile($sibling, $year, 'Tom', 'desk@example.com');
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_COUSIN')");
        $cousin = (int) $this->pdo->lastInsertId();
        $this->insertNotificationProfile($cousin, $year, 'Zoé', 'cousin-desk@example.com');
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_UNTOUCHED')");
        $untouched = (int) $this->pdo->lastInsertId();
        $this->insertNotificationProfile($untouched, $year, 'Max', 'untouched@example.com');

        $first = $this->repository->create($this->memberId, 'back@example.com', 'manual', 'inactive', null, null);
        $this->repository->create($sibling, 'back@example.com', 'manual', 'inactive', null, null);
        $this->repository->create($cousin, 'back@example.com', 'manual', 'inactive', null, null);
        $pendingElsewhere = $this->repository->create($untouched, 'back@example.com', 'manual', 'pending', null, null);
        $actor = $users->create('desk@example.com');

        $this->service->reactivateEmail($this->memberId, $first, $actor->id);

        $this->assertSame(
            ['desk@example.com', 'parent2@example.com', 'cousin-desk@example.com'],
            $this->alertRecipients
        );
        $this->assertTrue($this->repository->findById($pendingElsewhere)->isPending());
        $levels = $this->pdo
            ->query("SELECT DISTINCT level FROM event_log WHERE event_type = 'member_email_reactivated'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['security'], $levels);
    }

    /** Issue #1915: an address carried over by a registration tells the member. */
    public function testAnAddressReportedAsAddedTellsTheMembersCurrentAddresses(): void
    {
        $this->withSecurityAlerts();
        $this->withDeskAddressAndASecondParent();

        $this->service->reportAddressAdded($this->memberId, 'Nouvelle@Example.com');

        $this->assertSame(['desk@example.com', 'parent2@example.com'], $this->alertRecipients);
    }

    // --- issue #1531: the alerts are bounded per member ---

    /**
     * Removing an address is silent and ungated: an add, remove, add loop
     * mails the member's addresses at most SECONDARY_EMAIL_ALERTS_PER_WINDOW
     * times a day. Every addition still happens and is journaled at
     * `security`; each withheld alert is journaled, counts only.
     */
    public function testAnAddRemoveLoopIsAnnouncedAtMostTheBudgetADay(): void
    {
        $this->withSecurityAlerts(true);
        $this->withDeskAddressAndASecondParent();
        $this->mailService->method('send');
        $limit = MemberEmailService::SECONDARY_EMAIL_ALERTS_PER_WINDOW;

        for ($i = 0; $i <= $limit + 1; $i++) {
            $row = $this->service->addEmail($this->memberId, 'loop' . $i . '@attacker.example', 7)->row;
            $this->service->deleteEmail($this->memberId, $row->id, 7);
        }

        $this->assertCount($limit * 2, $this->alertRecipients, 'two current addresses, each told at most the budget');
        $added = $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'member_email_added' AND level = 'security'"
        )->fetchColumn();
        $this->assertSame($limit + 2, (int) $added);
        $suppressed = $this->pdo->query(
            "SELECT level, context, user_account_id FROM event_log "
                . "WHERE event_type = 'secondary_email_alert_suppressed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $suppressed);
        $this->assertSame('warning', $suppressed[0]['level']);
        $this->assertSame(7, (int) $suppressed[0]['user_account_id']);
        $this->assertSame(
            ['change' => 'secondary_email_added', 'members' => 1, 'limit' => $limit, 'window_hours' => 24],
            json_decode((string) $suppressed[0]['context'], true)
        );
        $this->assertStringNotContainsString('@', (string) $suppressed[0]['context']);
    }

    /**
     * A confirmation carries no session: it spends the MEMBER's budget,
     * like the addition it follows; another member's budget is untouched,
     * and once the window has passed the alerts resume.
     */
    public function testConfirmationsShareTheMembersBudgetWhichRefillsAfterTheWindow(): void
    {
        $this->withSecurityAlerts(true);
        $this->withDeskAddressAndASecondParent();
        $limit = MemberEmailService::SECONDARY_EMAIL_ALERTS_PER_WINDOW;
        $alertLog = new \Core\Member\MemberEmailAlertLogRepository($this->pdo);
        $since = (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s');
        for ($i = 0; $i < $limit; $i++) {
            $alertLog->record($this->memberId, $since);
        }
        $rawToken = $this->addPendingRowAndCaptureToken('nouvelle@example.com');

        $this->assertTrue($this->service->confirmEmail($this->lastRowId, $rawToken));
        $this->assertSame([], $this->alertRecipients, 'budget spent: withheld');

        $this->pdo->prepare('UPDATE member_email_alert_log SET created_at = ?')
            ->execute([(new \DateTimeImmutable('-25 hours'))->format('Y-m-d H:i:s')]);
        $rawToken = $this->addPendingRowAndCaptureToken('encore@example.com');
        $this->assertTrue($this->service->confirmEmail($this->lastRowId, $rawToken));
        $this->assertSame(['desk@example.com', 'parent2@example.com', 'nouvelle@example.com'], $this->alertRecipients);
    }

    /**
     * A counter that cannot be read counts nothing: the warning is sent
     * rather than silenced.
     */
    public function testAnUnreadableBudgetNeverSilencesTheAlert(): void
    {
        $this->withSecurityAlerts(true);
        $this->withDeskAddressAndASecondParent();
        $this->mailService->method('send');
        $this->pdo->exec('DROP TABLE member_email_alert_log');

        $this->service->addEmail($this->memberId, 'nouvelle@example.com', null);

        $this->assertSame(['desk@example.com', 'parent2@example.com'], $this->alertRecipients);
    }

    public function testARefusedReactivationTellsNobody(): void
    {
        $this->withSecurityAlerts();
        $this->withDeskAddressAndASecondParent();
        $valid = $this->repository->create($this->memberId, 'still@example.com', 'manual', 'pending', null, null);
        $this->repository->markValid($valid);

        try {
            $this->service->reactivateEmail($this->memberId, $valid, null);
            $this->fail('an address that is not inactive cannot be reactivated');
        } catch (MemberEmailException) {
            // Expected.
        }

        $this->assertSame([], $this->alertRecipients);
    }

    /**
     * Re-adding an address still pending resends its confirmation; it was
     * announced when it was first added.
     */
    public function testReAddingAPendingAddressIsNotAnnouncedAgain(): void
    {
        $this->withSecurityAlerts();
        $this->withDeskAddressAndASecondParent();
        $this->mailService->method('send');
        $this->service->addEmail($this->memberId, 'nouvelle@example.com', null);
        $this->alertRecipients = [];

        $this->service->addEmail($this->memberId, 'nouvelle@example.com', null);

        $this->assertSame([], $this->alertRecipients);
    }

    // ── a Desk-sourced row of a former address (issue #1539) ───────────

    /**
     * Last year Desk gave parent A's address, this year parent B's. The
     * Desk-sourced row of A's address waits for the next import to delete
     * it (issue #1100), and returns the member's id: so its own id would
     * reach A's mailbox, which is not the member's any more.
     */
    private function giveTheMemberADeskAddressReplacedThisYear(): int
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES
            ('2024-2025', '2024-09-01', '2025-08-31', 0), ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $current = (int) $this->pdo->lastInsertId();
        $previous = (int) $this->pdo->query("SELECT id FROM scout_years WHERE label = '2024-2025'")->fetchColumn();
        $this->insertNotificationProfile($this->memberId, $previous, 'Jean', 'parent-a@example.com');
        $this->insertNotificationProfile($this->memberId, $current, 'Jean', 'parent-b@example.com');

        return $this->repository->create(
            $this->memberId, 'parent-a@example.com', MemberEmail::SOURCE_DESK, MemberEmail::STATUS_VALID, null, null
        );
    }

    public function testADeskRowOfAFormerAddressCannotLiftTheBlockOnThatMailbox(): void
    {
        $staleRowId = $this->giveTheMemberADeskAddressReplacedThisYear();
        $this->blockAddress('parent-a@example.com');

        try {
            $this->service->unblockBounce($this->memberId, $staleRowId);
            $this->fail('A Desk row of a former address must not reach that mailbox.');
        } catch (MemberEmailException $e) {
            $this->assertSame(MemberEmailService::FORMER_DESK_ADDRESS_MESSAGE, $e->getMessage());
        }

        $this->assertTrue($this->bounceStates->find('parent-a@example.com')?->isBlocked());
    }

    public function testADeskRowOfAFormerAddressCannotRestoreItsGroupMail(): void
    {
        $staleRowId = $this->giveTheMemberADeskAddressReplacedThisYear();

        $this->expectException(MemberEmailException::class);
        $this->expectExceptionMessage(MemberEmailService::FORMER_DESK_ADDRESS_MESSAGE);
        $this->service->restoreGroupMail($this->memberId, $staleRowId, null, null);
    }

    /** Desk removed the address altogether: the row's is just as much a former one. */
    public function testADeskRowIsRefusedWhenTheLatestRecordCarriesNoAddress(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES
            ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $year = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted,
            last_name_encrypted) VALUES (?, ?, ?, ?)')->execute([
                $this->memberId, $year,
                $this->encryption->encrypt('Jean', 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            ]);
        $rowId = $this->repository->create(
            $this->memberId, 'parent-a@example.com', MemberEmail::SOURCE_DESK, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('parent-a@example.com');

        $this->expectException(MemberEmailException::class);
        $this->expectExceptionMessage(MemberEmailService::FORMER_DESK_ADDRESS_MESSAGE);
        $this->service->unblockBounce($this->memberId, $rowId);
    }

    /**
     * The other side: the Desk row of the CURRENT address — the override
     * row the page lists with its own id — still works, whatever the case
     * Desk exported it with.
     */
    public function testTheDeskRowOfTheCurrentAddressStillLiftsItsBlock(): void
    {
        $this->giveTheMemberADeskAddressReplacedThisYear();
        $currentRowId = $this->repository->create(
            $this->memberId, 'Parent-B@example.com', MemberEmail::SOURCE_DESK, MemberEmail::STATUS_VALID, null, null
        );
        $this->blockAddress('parent-b@example.com');

        $this->assertTrue($this->service->unblockBounce($this->memberId, $currentRowId));
        $this->assertFalse($this->service->restoreGroupMail($this->memberId, $currentRowId, null, null));
    }

    /**
     * A manual row is not Desk's word, so it is never compared with the
     * Desk address: a confirmed secondary address that happens to be the
     * former Desk one stays the member's to manage.
     */
    public function testAConfirmedManualRowIsNotComparedWithTheDeskAddress(): void
    {
        $this->giveTheMemberADeskAddressReplacedThisYear();
        $rawToken = $this->addPendingRowAndCaptureToken('secondaire@example.com');
        $this->assertTrue($this->service->confirmEmail($this->lastRowId, $rawToken));
        $this->blockAddress('secondaire@example.com');

        $this->assertTrue($this->service->unblockBounce($this->memberId, $this->lastRowId));
    }

    // ── the member's own Desk address (issue #2143) ───────────────────

    private function giveTheMemberADeskAddress(string $email): void
    {
        $year = (int) (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $this->insertNotificationProfile($this->memberId, $year, 'Camille', $email);
    }

    private function manualRow(string $email, string $status = MemberEmail::STATUS_PENDING): int
    {
        $id = $this->repository->create($this->memberId, $email, MemberEmail::SOURCE_MANUAL, $status, null, null);
        if ($status === MemberEmail::STATUS_INACTIVE) {
            $this->repository->markInactive($id);
        }

        return $id;
    }

    /** @return list<string> */
    private function sentTo(?string $deskEmail): array
    {
        return array_map(
            static fn(MemberEmail $row): string => $row->email,
            $this->service->resolveValidAddressesForMassMail($this->memberId, $deskEmail)
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deskSpellings')]
    public function testAddingTheDeskAddressIsRefusedThoughNoRowExists(string $typed): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $this->mailService->expects($this->never())->method('send');

        try {
            $this->service->addEmail($this->memberId, $typed, null);
            $this->fail('The Desk address was accepted as a secondary one.');
        } catch (MemberEmailException $e) {
            $this->assertSame("C'est déjà votre adresse importée depuis Desk.", $e->getMessage());
        }
        $this->assertSame([], $this->repository->findByMember($this->memberId));
    }

    public static function deskSpellings(): iterable
    {
        yield 'as imported' => ['desk@example.com'];
        yield 'other case and spaces' => ['  Desk@Example.COM '];
    }

    public function testAddingTheDeskAddressIsRefusedOverAPendingRowAndSendsNothing(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $this->manualRow('desk@example.com');
        $this->mailService->expects($this->never())->method('send');

        $this->expectException(MemberEmailException::class);
        $this->expectExceptionMessage("C'est déjà votre adresse importée depuis Desk.");
        $this->service->addEmail($this->memberId, 'desk@example.com', null);
    }

    /**
     * The members already hit need do nothing: a pending row at the Desk
     * address — typed by hand, or a secondary address an import made the
     * Desk one — holds no mailing back, and the record shows the address
     * once, as the imported one.
     */
    public function testAPendingRowAtTheDeskAddressIsTheDeskAddress(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $rowId = $this->manualRow('desk@example.com');

        $this->assertSame(['desk@example.com'], $this->sentTo('desk@example.com'));
        $rows = $this->service->listForMember($this->memberId, 'desk@example.com');
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->isDeskSourced() && $rows[0]->isValid());
        $this->assertSame(0, $rows[0]->id);
        // Nothing was rewritten: the row is as the member left it.
        $this->assertTrue($this->repository->findById($rowId)->isPending());
    }

    public function testAConfirmedRowThatBecameTheDeskAddressIsSentToAndShownOnce(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $rowId = $this->manualRow('desk@example.com', MemberEmail::STATUS_VALID);

        $this->assertSame(['desk@example.com'], $this->sentTo('desk@example.com'));
        $rows = $this->service->listForMember($this->memberId, 'desk@example.com');
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->isDeskSourced());
        $this->assertSame($rowId, $rows[0]->id);
    }

    public function testADeactivatedRowAtTheDeskAddressStaysExcludedAndCanBeReactivated(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $rowId = $this->manualRow('desk@example.com', MemberEmail::STATUS_INACTIVE);

        $this->assertSame([], $this->sentTo('desk@example.com'));
        $rows = $this->service->listForMember($this->memberId, 'desk@example.com');
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->isDeskSourced() && $rows[0]->isInactive());

        $this->service->reactivateEmail($this->memberId, $rows[0]->id, null);
        $this->assertSame(['desk@example.com'], $this->sentTo('desk@example.com'));
        $this->assertSame($rowId, $rows[0]->id);
    }

    public function testASuspendedDeskAddressStaysExcludedWhateverRowStandsThere(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $this->manualRow('desk@example.com');
        $this->blockAddress('desk@example.com');

        $this->assertSame([], $this->sentTo('desk@example.com'));
        $this->assertTrue($this->service->everyAddressIsBlockedForMassMail($this->memberId, 'desk@example.com'));
        // And the line the record shows can lift it, row id 0 included.
        $this->assertTrue($this->service->unblockBounce($this->memberId, 0, 'desk@example.com'));
    }

    /** Deleting it would lift the deactivation by the back door. */
    #[\PHPUnit\Framework\Attributes\TestWith([MemberEmail::STATUS_INACTIVE])]
    #[\PHPUnit\Framework\Attributes\TestWith([MemberEmail::STATUS_PENDING])]
    public function testARowAtTheDeskAddressCannotBeDeleted(string $status): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $rowId = $this->manualRow('desk@example.com', $status);

        try {
            $this->service->deleteEmail($this->memberId, $rowId, null);
            $this->fail('The row standing at the Desk address was deleted.');
        } catch (MemberEmailException $e) {
            $this->assertSame("L'adresse importée depuis Desk ne peut pas être supprimée.", $e->getMessage());
        }
        $this->assertSame($status, $this->repository->findById($rowId)?->status);
    }

    /** Desk vouches for it, so an unconfirmed row there can lift its block. */
    public function testAnUnconfirmedRowAtTheDeskAddressIsProvenByDesk(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $rowId = $this->manualRow('desk@example.com', MemberEmail::STATUS_INACTIVE);
        $this->blockAddress('desk@example.com');

        $this->assertTrue($this->service->unblockBounce($this->memberId, $rowId));
    }

    public function testARowAtTheDeskAddressTakesNoPlaceUnderTheCap(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $this->manualRow('desk@example.com');
        for ($i = 1; $i < MemberEmailService::MAX_MANUAL_EMAILS; $i++) {
            $this->manualRow("other{$i}@example.com");
        }

        $added = $this->service->addEmail($this->memberId, 'last@example.com', null);

        $this->assertSame(MemberEmailAdditionOutcome::Added, $added->outcome);
    }

    /** The mailing reaches the member through such a row, so its unsubscribe is journalled too. */
    public function testUnsubscribingThroughAPendingRowAtTheDeskAddressIsJournalled(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $this->manualRow('desk@example.com');
        // A claim on somebody else's address stays unjournalled: nothing proves it.
        $this->manualRow('claimed@example.com');

        $this->service->unsubscribe('claimed@example.com');
        $this->service->unsubscribe('desk@example.com');

        $lines = $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'member_email_unsubscribed'"
        )->fetchColumn();
        $this->assertSame(1, (int) $lines);
    }

    /** A past year's record lists no Desk line, and not the current one as a secondary either. */
    public function testAPastRecordDoesNotListTheCurrentDeskAddressAsSecondary(): void
    {
        $this->giveTheMemberADeskAddress('desk@example.com');
        $this->manualRow('desk@example.com');

        $this->assertSame([], $this->service->listForMember($this->memberId, null));
    }

    /** One outcome per case, and an e-mail only for the two that announce one. */
    public function testAddingAnAddressAlreadyThereSaysWhatItIs(): void
    {
        $recipients = [];
        $this->recordRecipients($this->exactly(2), $recipients);
        $add = fn() => $this->service->addEmail($this->memberId, 'again@example.com', null);

        $first = $add();
        $this->assertSame(MemberEmailAdditionOutcome::Added, $first->outcome);
        $this->assertSame(MemberEmailAdditionOutcome::AwaitingConfirmation, $add()->outcome);

        $this->pdo->prepare('UPDATE member_emails SET last_confirmation_sent_at = ? WHERE id = ?')
            ->execute([(new \DateTimeImmutable('-6 minutes'))->format('Y-m-d H:i:s'), $first->row->id]);
        $this->assertSame(MemberEmailAdditionOutcome::ConfirmationResent, $add()->outcome);

        $this->repository->markValid($first->row->id);
        $this->assertSame(MemberEmailAdditionOutcome::AlreadyConfirmed, $add()->outcome);

        $this->repository->markInactive($first->row->id);
        $this->assertSame(MemberEmailAdditionOutcome::Deactivated, $add()->outcome);
    }

    /**
     * Adds a pending row directly (bypassing addEmail()'s own MailService
     * call, since these tests only care about the token, not the send) and
     * captures the id + raw token for confirmEmail() assertions.
     */
    private function addPendingRowAndCaptureToken(string $email): string
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = password_hash($rawToken, PASSWORD_DEFAULT);
        $this->lastRowId = $this->repository->create(
            $this->memberId, $email, MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_PENDING,
            $tokenHash, new \DateTimeImmutable('+48 hours')
        );

        return $rawToken;
    }
}
