<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Import\MemberRepository;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\OfficialDocuments\Security\OwnMemberOnly;
use Modules\Registration\Repository\ConfirmationSendRepository;
use Modules\Registration\Repository\ImportedMemberRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;
use Modules\Registration\Repository\RegistrationYearCodeRepository;
use Modules\Registration\Service\ConfirmationSendLimiter;
use Modules\Registration\Service\ExistingMemberGuard;
use Modules\Registration\Service\MigrationService;
use Modules\Registration\Service\ReconciliationService;
use Modules\Registration\Service\RegistrationException;
use Modules\Registration\Service\RegistrationService;
use Modules\Registration\Service\RequestStatusService;
use Modules\Registration\Service\SecondaryEmailService;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;

/**
 * Issue #1518, the whole scenario through the real classes: a signed-in
 * parent files a registration request in the name and birth date of
 * ANOTHER family's child, who is already a member; adds a second address
 * of their own to it and confirms it from that mailbox; the request is
 * accepted; Desk is imported. The question asked at the end is the one
 * that matters — does the attacker's address open that child's record and
 * health record? — not whether some intermediate flag was set.
 *
 * Two doors, two tests. The public form refuses the request outright
 * (Service\ExistingMemberGuard). A request that got in anyway — filed
 * before that refusal existed, here — is never linked to a member who
 * existed before it (Service\ReconciliationService), so its confirmed
 * address never becomes a login on that child.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RegistrationRequestForAnExistingMemberTest extends TestCase
{
    private const ATTACKER = 'attacker@example.com';
    private const ATTACKER_SECOND = 'attacker.second@example.com';
    private const TARGET_FAMILY = 'target-family@example.com';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private RegistrationRequestRepository $requests;
    private MemberService $memberService;
    private int $currentYearId;
    private int $nextYearId;
    private int $targetMemberId;
    /** @var list<array{to: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->requests = new RegistrationRequestRepository($this->pdo, $this->encryption);

        $this->currentYearId = RegistrationTestHelper::insertScoutYear(
            $this->pdo,
            '2026-2027',
            '2026-09-01',
            '2027-08-31'
        );
        $this->nextYearId = RegistrationTestHelper::insertScoutYear(
            $this->pdo,
            '2027-2028',
            '2027-09-01',
            '2028-08-31'
        );

        // The target: a member for a year already, with their family's
        // address in Desk.
        $this->targetMemberId = RegistrationTestHelper::insertMember(
            $this->pdo,
            'TARGET',
            new \DateTimeImmutable('-1 year')
        );
        RegistrationTestHelper::insertMemberYearRow(
            $this->pdo,
            $this->encryption,
            $this->targetMemberId,
            $this->currentYearId,
            'Dupont',
            'Léa',
            '2019-06-01',
            email: self::TARGET_FAMILY
        );

        $connection = Connection::withPdo($this->pdo);
        $this->memberService = new MemberService(
            new MemberYearRepository($this->pdo),
            new MemberProfileRepository($connection, $this->encryption),
            null,
            new MemberEmailRepository($this->pdo, $this->encryption)
        );

        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_SESSION = [];
    }

    public function testThePublicFormRefusesTheRequestAndFilesNothing(): void
    {
        AuthSession::login(1, self::ATTACKER, 'identified');

        try {
            $this->registrationService()->submit(
                $this->nextYearId,
                '2027-2028',
                $this->fields(),
                null,
                [],
                'Louveteaux — 1ère année',
                true
            );
            $this->fail('A request in the name of a member was filed.');
        } catch (RegistrationException $e) {
            $this->assertSame(ExistingMemberGuard::MESSAGE, $e->getMessage());
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
        $this->assertSame([], $this->sent);
    }

    public function testARequestThatGotInNeverOpensTheTargetsRecordNorItsHealthRecord(): void
    {
        // Filed before the refusal existed: the repository, as the public
        // form wrote it then.
        $requestId = $this->requests->create($this->nextYearId, $this->fields(), null, [])['id'];

        // The attacker, signed in as the request's contact address, adds a
        // second address of theirs and confirms it from that mailbox.
        $secondary = $this->secondaryEmailService();
        $row = $secondary->addEmail($requestId, self::ATTACKER_SECOND);
        $this->assertSame(1, preg_match('/token=([0-9a-f]{64})/', $this->lastMailTo(self::ATTACKER_SECOND), $token));
        $this->assertTrue($secondary->confirmEmail($row->id, $token[1]));

        // A chief accepts it: nothing on the request says the child is a member.
        $journal = new JournalService(new JournalRepository($this->pdo));
        (new RequestStatusService($this->requests, $journal))->accept($this->requireRequest($requestId), null);

        // Next year's Desk import: the same child, the same member record.
        $this->assertSame($this->targetMemberId, (new MemberRepository($this->pdo))->upsertByDeskId('TARGET'));
        $targetNextYear = RegistrationTestHelper::insertMemberYearRow(
            $this->pdo,
            $this->encryption,
            $this->targetMemberId,
            $this->nextYearId,
            'Dupont',
            'Léa',
            '2019-06-01',
            email: self::TARGET_FAMILY
        );
        $migration = $this->migrationService($journal);
        (new ReconciliationService(
            new ImportedMemberRepository($this->pdo, $this->encryption),
            $this->requests,
            $migration,
            $journal,
            static fn(): bool => true
        ))->reconcileForYear($this->nextYearId);

        $this->assertSame('accepted', $this->requireRequest($requestId)->status);
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM member_emails')->fetchColumn(),
            'the attacker\'s address became a login identity of the target'
        );
        $this->assertFalse($this->opensRecordAndHealthRecord(self::ATTACKER_SECOND, $targetNextYear));
        $this->assertFalse($this->opensRecordAndHealthRecord(self::ATTACKER, $targetNextYear));
        // The family itself is untouched.
        $this->assertTrue($this->opensRecordAndHealthRecord(self::TARGET_FAMILY, $targetNextYear));

        // The assertions above can fail: the link an admin may still make
        // by hand, choosing to take the addresses over, is exactly what
        // would open it — which is why it is a person's decision, shown
        // before it is made (#2029), and never the import's.
        $migration->migrate($requestId, $this->targetMemberId, null);
        $this->assertTrue($this->opensRecordAndHealthRecord(self::ATTACKER_SECOND, $targetNextYear));
    }

    /**
     * Issue #2029 — the same request under another spelling is refused at
     * the public form; one that only resembles the member gets in, and the
     * manual link without the addresses opens nothing.
     */
    public function testAnotherSpellingIsRefusedAndALinkWithoutTheAddressesOpensNothing(): void
    {
        AuthSession::login(1, self::ATTACKER, 'identified');
        $service = $this->registrationService();
        $slot = 'Louveteaux — 1ère année';
        foreach ([['Dupont', 'Lea'], ['Du-pont', 'Léa'], ["D'upont", 'Léa']] as [$last, $first]) {
            try {
                $service->submit(
                    $this->nextYearId,
                    '2027-2028',
                    ['child_last_name' => $last, 'child_first_name' => $first] + $this->fields(),
                    null,
                    [],
                    $slot,
                    true
                );
                $this->fail("« {$first} {$last} » was filed for a child who is a member.");
            } catch (RegistrationException $e) {
                $this->assertSame(ExistingMemberGuard::MESSAGE, $e->getMessage());
            }
        }
        $this->assertSame([], $this->sent);

        $service->submit(
            $this->nextYearId,
            '2027-2028',
            ['child_first_name' => 'Léa Marie'] + $this->fields(),
            null,
            [],
            $slot,
            true
        );
        AuthSession::logout();
        $requestId = (int) $this->pdo->query('SELECT id FROM registration_requests')->fetchColumn();
        (new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption))
            ->createImported($requestId, self::ATTACKER_SECOND, 'valid');

        $preview = RegistrationTestHelper::linkPreviewService($this->pdo, $this->encryption)
            ->preview($this->requireRequest($requestId), 'TARGET');
        $this->assertTrue($preview->needsConfirmation());
        $this->assertSame([self::ATTACKER_SECOND], array_values($preview->addresses));

        $this->migrationService(new JournalService(new JournalRepository($this->pdo)))
            ->migrate($requestId, $this->targetMemberId, 1, []);

        $this->assertSame('encoded', $this->requireRequest($requestId)->status);
        $targetYear = (int) $this->pdo->query('SELECT id FROM member_years')->fetchColumn();
        $this->assertFalse($this->opensRecordAndHealthRecord(self::ATTACKER_SECOND, $targetYear));
        $this->assertTrue($this->opensRecordAndHealthRecord(self::TARGET_FAMILY, $targetYear));
    }

    /**
     * Whether $email, signed in, passes both doors: the member record's own
     * check, and the health record's (`OwnMemberOnly`, which
     * `HealthSheetController` asks before every read, save and clear).
     */
    private function opensRecordAndHealthRecord(string $email, int $memberYearId): bool
    {
        AuthSession::login(99, $email, 'identified');
        $record = $this->memberService->canAccess($email, $memberYearId, 'identified');
        $healthRecord = (new OwnMemberOnly($this->memberService))->allows($memberYearId);
        AuthSession::logout();
        $this->assertSame($record, $healthRecord);

        return $record && $healthRecord;
    }

    /**
     * @return array{
     *   parent_name: string, child_last_name: string, child_first_name: string,
     *   gender: string, birth_date: string, street: string, number: string,
     *   postal_code: string, city: string, email: string, phone1: string,
     *   phone2: ?string, remarks: ?string, previous_unit_answer: string
     * }
     */
    private function fields(): array
    {
        return [
            'parent_name' => 'Parent Inconnu', 'child_last_name' => 'Dupont', 'child_first_name' => 'Léa',
            'gender' => 'F', 'birth_date' => '2019-06-01', 'street' => 'Rue Neuve', 'number' => '1',
            'postal_code' => '1000', 'city' => 'Bruxelles', 'email' => self::ATTACKER,
            'phone1' => '0470000000', 'phone2' => null, 'remarks' => null, 'previous_unit_answer' => 'no',
        ];
    }

    private function requireRequest(int $id): \Modules\Registration\Repository\RegistrationRequest
    {
        $request = $this->requests->findById($id);
        $this->assertNotNull($request);

        return $request;
    }

    private function mailService(): MailService
    {
        $mail = $this->createStub(MailService::class);
        $mail->method('send')->willReturnCallback(
            function (string $to, string $subject, string $bodyHtml, string $bodyText = ''): void {
                $this->sent[] = ['to' => $to, 'body' => $bodyHtml . $bodyText];
            }
        );

        return $mail;
    }

    private function lastMailTo(string $to): string
    {
        foreach (array_reverse($this->sent) as $mail) {
            if ($mail['to'] === $to) {
                return $mail['body'];
            }
        }
        $this->fail('No e-mail went to ' . $to);
    }

    private function registrationService(): RegistrationService
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'Public', 'desc', null, '^[0-9]+$');
        $settings->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $this->currentYearId);
        $scoutYears = new ScoutYearService($this->pdo);
        $resolver = new ScoutYearResolver($scoutYears, $settings, new MemberYearRepository($this->pdo));
        $journal = new JournalService(new JournalRepository($this->pdo));

        return new RegistrationService(
            $this->requests,
            new ExistingMemberGuard(new ImportedMemberRepository($this->pdo, $this->encryption), $resolver),
            new RegistrationYearCodeRepository($this->pdo),
            $resolver,
            $scoutYears,
            $settings,
            $this->mailService(),
            RegistrationTestHelper::emailRenderer($this->pdo, $journal),
            $journal,
            'https://example.com',
            'Unité Test'
        );
    }

    private function secondaryEmailService(): SecondaryEmailService
    {
        $twig = \Core\View\TwigFactory::create(
            dirname(__DIR__, 2) . '/core/View/templates',
            false,
            ['registration' => dirname(__DIR__, 2) . '/modules/registration/views']
        );

        return new SecondaryEmailService(
            new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption),
            $this->mailService(),
            EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'registration'),
            new JournalService(new JournalRepository($this->pdo)),
            'https://example.com',
            'Unité Test',
            new ConfirmationSendLimiter(new ConfirmationSendRepository($this->pdo))
        );
    }

    private function migrationService(JournalService $journal): MigrationService
    {
        return new MigrationService(
            $this->pdo,
            $this->requests,
            new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption),
            new MemberEmailRepository($this->pdo, $this->encryption),
            $journal
        );
    }
}
