<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Import\FunctionRepository;
use Core\Import\ImportJournalRepository;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberEmailService;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\CampaignRepository;
use Modules\Finance\Repository\CampaignRowRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Service\CampaignReminderService;
use Modules\Finance\Service\CampaignService;
use Modules\Finance\Service\ReceivableQrTokenService;
use Modules\MassMail\Repository\AudienceRepository;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\EmailAttachmentRepository;
use Modules\MassMail\Repository\EmailRepository;
use Modules\MassMail\Repository\MailingListRepository;
use Modules\MassMail\Repository\MemberResolutionRepository;
use Modules\MassMail\Repository\SuppressedAddressRepository;
use Modules\MassMail\Repository\TargetRepository;
use Modules\MassMail\Service\MailingListService;
use Modules\MassMail\Service\MassMailService;
use Modules\MassMail\Service\MergeDraftService;
use Modules\MassMail\Service\MergeRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\MassMail\MassMailAccessFactory;
use Tests\Modules\MassMail\MassMailTestHelper;

/**
 * Issue #2185, from end to end: the reminder of a child who has left the
 * unit is not only IN the draft, it is addressed to them once the send is
 * started — the real draft, the real recipient freeze, no double.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ReminderToADepartedMemberTest extends TestCase
{
    public function testTheSendReachesTheDepartedMembersLastKnownAddress(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($pdo);
        MassMailTestHelper::createTables($pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($pdo);
        $lastYear = FinanceTestHelper::createScoutYear($pdo, '2024-2025', '2024-09-01', '2025-08-31', false);
        $thisYear = FinanceTestHelper::createScoutYear($pdo, '2025-2026', '2025-09-01', '2026-08-31', true);
        $pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', "
            . (int) $pdo->lastInsertId() . ", 'Meute A')");

        // Gone: Desk imported this year without them.
        $pdo->exec("INSERT INTO members (desk_id) VALUES ('D-PARTI')");
        $departedId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                                       email_encrypted, email_blind_index, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        )->execute([
            $departedId,
            $lastYear,
            $encryption->encrypt('Noa', 'member_years.first_name'),
            $encryption->encrypt('Parti', 'member_years.last_name'),
            $encryption->encrypt('parti@test.be', 'member_years.email'),
            $encryption->blindIndex('parti@test.be', 'email'),
        ]);

        $accountRepository = new AccountRepository($pdo, $encryption);
        $accountId = $accountRepository->create(
            'Compte Unité',
            Account::TYPE_BANK,
            null,
            'BE71096123456769',
            'Unité',
            'intendant'
        );
        $campaigns = new CampaignRepository($pdo);
        $rows = new CampaignRowRepository($pdo, $encryption);
        $receivables = new ExpectedReceivableRepository($pdo, $encryption);
        $campaignId = $campaigns->create('Cotisations', $thisYear, $accountId, null, 'c.xlsx', [], 7);
        $receivables->create(
            CampaignService::SOURCE_MODULE,
            $rows->create($campaignId, $departedId, 4500, 1, []),
            $accountId,
            4500,
            '+++100/0000/00001+++',
            null,
            $departedId
        );

        $sectionService = new SectionService(
            new SectionRepository($connection),
            new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($pdo))
        );
        $memberService = new MemberService(
            new MemberYearRepository($pdo),
            new MemberProfileRepository($connection, $encryption)
        );
        $scoutYears = new ScoutYearService($pdo);
        $resolution = new MemberResolutionRepository($pdo, $encryption);
        $audiences = new AudienceRepository($pdo, $encryption);
        $emails = new EmailRepository($pdo);
        $deliveries = new DeliveryRepository($pdo, $encryption);
        $massMail = new MassMailService(
            $emails,
            $deliveries,
            new TargetRepository($pdo),
            new EmailAttachmentRepository($pdo),
            new FileRepository($pdo),
            new MailingListService(
                new MailingListRepository($pdo),
                $resolution,
                $sectionService,
                new FunctionRepository($pdo)
            ),
            $memberService,
            new MemberEmailService(
                new MemberEmailRepository($pdo, $encryption),
                $this->createStub(MailService::class),
                EmailTemplateRendererFactory::overTestDatabase($pdo, $this->createStub(\Twig\Environment::class)),
                new JournalService(new JournalRepository($pdo)),
                $sectionService,
                $memberService,
                $scoutYears,
                'https://example.test',
                'Test Unité'
            ),
            $sectionService,
            $this->createStub(MailService::class),
            new SchedulerService(new SchedulerRepository($pdo)),
            new JournalService(new JournalRepository($pdo)),
            new HtmlSanitizer(),
            $scoutYears,
            new ImportJournalRepository($pdo),
            sys_get_temp_dir(),
            $audiences,
            $resolution,
            new SuppressedAddressRepository($pdo),
            new MergeRenderer()
        );

        $reminders = new CampaignReminderService(
            $rows,
            $receivables,
            FinanceTestHelper::allocationService($pdo, $encryption, $receivables),
            $accountRepository,
            $memberService,
            new ReceivableQrTokenService($encryption),
            'https://example.test',
            new MergeDraftService(
                $massMail,
                $audiences,
                MassMailAccessFactory::create($pdo, $encryption, $sectionService),
                $memberService,
                $sectionService
            )
        );
        $campaign = $campaigns->findById($campaignId);
        self::assertNotNull($campaign);

        $draft = $reminders->createDraft($campaign, 'admin', 'tresorier@test.be', null);

        $emailId = (int) substr($draft->url, (int) strrpos($draft->url, '/') + 1);
        $massMail->moveToTest($emailId, null);
        $massMail->startSending($emailId, null);

        $queued = $pdo->query('SELECT id FROM mass_mail_deliveries')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $queued);
        $delivery = $deliveries->findById((int) $queued[0]);
        $this->assertNotNull($delivery);
        $this->assertSame('parti@test.be', $delivery->emailAddress);
    }
}
