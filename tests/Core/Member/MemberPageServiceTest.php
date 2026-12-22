<?php

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Badge\BadgeRepository;
use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Import\AgeBranchRepository;
use Core\Import\MemberYearRepository;
use Core\Member\MemberDocumentRepository;
use Core\Member\MemberDocumentService;
use Core\Member\MemberEmailRepository;
use Core\Mail\Feedback\Bounce\BounceCategory;
use Core\Mail\Feedback\Bounce\BounceSeverity;
use Core\Member\MemberEmailService;
use Core\Member\MemberPageService;
use Core\Member\MemberProfile;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Module\FormationPathProvider;
use Core\Module\MemberPaymentProvider;
use Core\Module\MemberPaymentView;
use Core\Module\FormationPathView;
use Core\Module\SectionResponsableProvider;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Calendar\Api\CalendarEventLookupInterface;
use Modules\Calendar\Api\EventSummary;
use Modules\Gallery\Api\GalleryAlbumProvider;
use Modules\MassMail\Api\MassMailQueryInterface;
use Modules\OfficialDocuments\Api\DocumentLink;
use Modules\OfficialDocuments\Api\MemberOfficialDocumentsProvider;
use Modules\OfficialDocuments\Api\OfficialDocumentsSummary;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MemberPageServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private SectionService $sectionService;
    private MemberService $memberService;
    private BadgeRepository $badgeRepository;
    private MemberBadgeRepository $memberBadgeRepository;
    private AgeBranchRepository $ageBranchRepository;
    private MemberDocumentService $memberDocumentService;
    private MemberEmailService $memberEmailService;
    private \Core\Mail\Feedback\Bounce\BounceStateRepository $bounceStates;
    private \Core\Member\SectionDocumentService $sectionDocumentService;
    private int $scoutYearId;
    private int $sectionId;
    private int $branchId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $this->memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $this->sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, $this->memberBadgeRepository)
);
        $this->memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository($connection, $this->encryption)
);
        $this->badgeRepository = new BadgeRepository($this->pdo);
        $this->ageBranchRepository = new AgeBranchRepository($this->pdo);
        $this->memberDocumentService = new MemberDocumentService(new MemberDocumentRepository($this->pdo));
        $this->memberEmailService = new MemberEmailService(
            new MemberEmailRepository($this->pdo, $this->encryption),
            $this->createStub(\Core\Mail\MailService::class),
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $this->createStub(\Twig\Environment::class)),
            $this->createStub(\Core\Journal\JournalService::class),
            $this->sectionService,
            $this->memberService,
            new \Core\Config\ScoutYearService($this->pdo),
            'https://example.test',
            'Test Unité'
        );
        // The bounce state, so `bounceFor()` can answer at all: without
        // it every bounce question is « jamais rebondi » and the block
        // panel below can never be built.
        $this->bounceStates = new \Core\Mail\Feedback\Bounce\BounceStateRepository($this->pdo, $this->encryption);
        $this->memberEmailService = new MemberEmailService(
            new MemberEmailRepository($this->pdo, $this->encryption),
            $this->createStub(\Core\Mail\MailService::class),
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $this->createStub(\Twig\Environment::class)),
            $this->createStub(\Core\Journal\JournalService::class),
            $this->sectionService,
            $this->memberService,
            new \Core\Config\ScoutYearService($this->pdo),
            'https://example.test',
            'Test Unité',
            // Named, because `$emailDomainValidator` sits between: passed
            // positionally this would hand the validator a BounceService.
            bounces: new \Core\Mail\Feedback\Bounce\BounceService($this->bounceStates)
        );

        $settingService = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $settingService->register('section_document_compression_enabled', '1', 'boolean', 'x', 'x');
        $settingService->register('section_document_compression_quality', \Core\Pdf\PdfCompressor::QUALITY_BALANCED, 'select', 'x', 'x');
        $settingService->register('section_document_compression_backend', \Core\Pdf\PdfCompressor::BACKEND_NONE, 'text', 'x', 'x', null, null, null, false);
        $storagePath = sys_get_temp_dir() . '/member_page_service_test_' . uniqid();
        $this->sectionDocumentService = new \Core\Member\SectionDocumentService(
            new \Core\Member\SectionDocumentRepository($this->pdo),
            new \Core\Member\SectionMembershipRepository($this->pdo),
            new \Core\File\EncryptedFileStorageService(new \Core\File\FileRepository($this->pdo), $this->encryption, $storagePath),
            new \Core\File\FileRepository($this->pdo),
            $this->sectionService,
            new \Core\Config\ScoutYearService($this->pdo),
            $this->createStub(\Core\Journal\JournalService::class),
            new \Core\Scheduler\SchedulerService(new \Core\Scheduler\SchedulerRepository($this->pdo)),
            $settingService
        );

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 20)");
        $this->branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name, email) VALUES ('LOU01', {$this->branchId}, 'Meute A', 'meutea@example.com')");
        $this->sectionId = (int) $this->pdo->lastInsertId();
    }

    /**
     * The window of seasons the member's own page lists, anchored on the
     * public year this test sets (or, unset, the date's year).
     */
    private function privateDocumentYears(): \Core\Member\PrivateDocumentYears
    {
        $scoutYears = new \Core\Config\ScoutYearService($this->pdo);

        return new \Core\Member\PrivateDocumentYears(
            new \Core\ScoutYear\ScoutYearResolver(
                $scoutYears,
                $this->publicYearSettings(),
                new MemberYearRepository($this->pdo)
            ),
            $scoutYears
        );
    }

    private ?\Core\Config\SettingService $publicYearSettings = null;

    private function publicYearSettings(): \Core\Config\SettingService
    {
        if ($this->publicYearSettings === null) {
            $this->publicYearSettings = new \Core\Config\SettingService(
                new \Core\Config\SettingRepository($this->pdo)
            );
            $this->publicYearSettings->register(
                \Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR,
                // The fixture's year, never the date's: a test that sets
                // nothing must not drift out of the window as seasons pass.
                (string) $this->scoutYearId,
                'number',
                'Public',
                'desc',
                null,
                '^[0-9]+$',
                null,
                false
            );
        }

        return $this->publicYearSettings;
    }

    private function buildService(
        ?SectionResponsableProvider $responsableProvider = null,
        ?MassMailQueryInterface $massMailQuery = null,
        ?GalleryAlbumProvider $galleryAlbumProvider = null,
        ?CalendarEventLookupInterface $calendarEventLookup = null,
        ?FormationPathProvider $formationPathProvider = null,
        ?MemberPaymentProvider $memberPaymentProvider = null,
        ?MemberOfficialDocumentsProvider $officialDocuments = null
    ): MemberPageService {
        // The three CORE hooks travel through the registry, exactly as
        // the composition root wires them; the module-Api collaborators
        // stay constructor arguments (§7.5).
        $hooks = new \Core\Module\HookRegistry();
        if ($responsableProvider !== null) {
            $hooks->register(SectionResponsableProvider::class, $responsableProvider);
        }
        if ($formationPathProvider !== null) {
            $hooks->register(FormationPathProvider::class, $formationPathProvider);
        }
        if ($memberPaymentProvider !== null) {
            $hooks->register(MemberPaymentProvider::class, $memberPaymentProvider);
        }

        return new MemberPageService(
            $this->sectionService,
            $this->memberService,
            $this->badgeRepository,
            $this->memberBadgeRepository,
            $this->ageBranchRepository,
            $this->memberDocumentService,
            $this->memberEmailService,
            $this->sectionDocumentService,
            $this->privateDocumentYears(),
            $hooks,
            $massMailQuery,
            $galleryAlbumProvider,
            $calendarEventLookup,
            $officialDocuments
        );
    }

    private function createMemberInSection(string $deskId = 'DESK1'): MemberProfile
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('{$deskId}')");
        $memberId = (int) $this->pdo->lastInsertId();
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'ANIME'")->fetchColumn();
        if ($functionId === 0) {
            $this->pdo->exec("INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('ANIME', 'Animé', 'identified', 1)");
            $functionId = (int) $this->pdo->lastInsertId();
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$memberId, $this->scoutYearId, $this->encryption->encrypt('Jean', 'member_years.first_name'), $this->encryption->encrypt('Dupont', 'member_years.last_name')]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function)
             VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $this->sectionId]);

        return $this->memberService->getMemberProfile($memberYearId);
    }

    public function testThePersonalPageReceivesGroupMailConsentSeparatelyFromAddressStatus(): void
    {
        $profile = $this->createMemberInSection();
        $row = new \Core\Member\MemberEmail(7, $profile->memberId, 'desk@example.org', 'desk', 'valid',
            null, null, null, null, null, new \DateTimeImmutable());
        $this->memberEmailService = $this->createMock(MemberEmailService::class);
        $this->memberEmailService->method('listForMember')->willReturn([$row]);
        $this->memberEmailService->expects($this->once())->method('isUnsubscribedFromGroupMail')->with($row)->willReturn(true);
        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $this->assertSame([7 => true], $data['member_email_group_mail_unsubscribed']);
        $this->assertTrue($data['member_emails'][0]->isValid());
        $other = $this->buildService()->buildPageData($profile, $this->scoutYearId, false, true, Role::CHIEF);
        $this->assertSame([], $other['member_email_group_mail_unsubscribed']);
    }

    public function testBranchCardIsNullWhenMemberHasNoSection(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('NOSEC')");
        $memberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)');
        $stmt->execute([$memberId, $this->scoutYearId, $this->encryption->encrypt('No', 'member_years.first_name'), $this->encryption->encrypt('Section', 'member_years.last_name')]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $profile = $this->memberService->getMemberProfile($memberYearId);

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertNull($data['branch_card']);
        $this->assertNull($data['section_info']);
    }

    public function testBranchCardFallsBackToShippedDefaultLogoWhenNoneUploaded(): void
    {
        $profile = $this->createMemberInSection();

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertNotNull($data['branch_card']);
        $this->assertSame('Louveteaux', $data['branch_card']['label']);
        $this->assertNull($data['branch_card']['logo_file_id']);
        $this->assertSame('logo_louveteaux.png', $data['branch_card']['default_logo']);
        $this->assertSame('https://lesscouts.be/fr/site-parents/le-parcours-scout', $data['branch_card']['explanation_url']);
    }

    /**
     * Issue #473 — where to sew the insignia: the federation's article,
     * from the register of external sources, whatever the branch. A unit
     * that customised its branch link does not move this one: the article
     * is the same for every unit, so it is no setting.
     */
    public function testBranchCardCarriesTheInsigniaPlacementArticleFromTheRegister(): void
    {
        $profile = $this->createMemberInSection();
        $this->ageBranchRepository->setExplanationUrl($this->branchId, 'https://example.test/louveteaux');

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertNotNull($data['branch_card']);
        $this->assertSame(
            \Core\ExternalSource\ExternalSources::INSIGNIA_PLACEMENT_PAGE,
            $data['branch_card']['insignia_placement_url']
        );
    }

    public function testBranchCardUsesUploadedLogoAndCustomUrlWhenSet(): void
    {
        $profile = $this->createMemberInSection();
        $this->pdo->exec("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('logo.png', 'logo.png', 'image/png', 10, 'public')");
        $fileId = (int) $this->pdo->lastInsertId();
        $this->ageBranchRepository->setLogo($this->branchId, $fileId);
        $this->ageBranchRepository->setExplanationUrl($this->branchId, 'https://example.test/louveteaux');

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertSame($fileId, $data['branch_card']['logo_file_id']);
        $this->assertSame('https://example.test/louveteaux', $data['branch_card']['explanation_url']);
    }

    public function testBranchCardHasNoDefaultLogoForAnUnrecognizedBranch(): void
    {
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('MYSTERY', 'Mystery', 99)");
        $staffBranchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('MYSTERY', {$staffBranchId}, 'Mystery')");
        $staffSectionId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('CHIEF1')");
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('CHEF', 'Chef', 'admin', 1)");
        $functionId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)');
        $stmt->execute([$memberId, $this->scoutYearId, $this->encryption->encrypt('Chief', 'member_years.first_name'), $this->encryption->encrypt('One', 'member_years.last_name')]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)');
        $stmt->execute([$memberYearId, $functionId, $staffSectionId]);
        $profile = $this->memberService->getMemberProfile($memberYearId);

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::ADMIN);

        $this->assertNotNull($data['branch_card']);
        $this->assertNull($data['branch_card']['logo_file_id']);
        $this->assertNull($data['branch_card']['default_logo']);
    }

    public function testSectionInfoIncludesSectionNameAndEmail(): void
    {
        $profile = $this->createMemberInSection();

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertSame('Meute A', $data['section_info']['section']['name']);
        $this->assertSame('meutea@example.com', $data['section_info']['section']['email']);
    }

    public function testSectionInfoResponsableIsNullWhenNoProviderWired(): void
    {
        $profile = $this->createMemberInSection();

        $data = $this->buildService(null)->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertNull($data['section_info']['responsable']);
        $this->assertFalse($data['trombinoscope_enabled']);
    }

    public function testSectionInfoResolvesResponsableWithRealAddress(): void
    {
        $lead = $this->createMemberInSection('LEAD1');
        // Give the lead a postal address — hydrateMemberProfile() (which
        // backs every SectionResponsableProvider implementation) never
        // loads addresses, so MemberPageService must re-resolve via
        // MemberService::findProfileByMemberAndYear() to get this.
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_addresses (member_year_id, address_type, street_encrypted, number_encrypted, postal_code_encrypted, city_encrypted, country_encrypted)
             VALUES (?, "home", ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $lead->memberYearId,
            $this->encryption->encrypt('Rue de la Station', 'member_addresses.street'),
            $this->encryption->encrypt('12', 'member_addresses.number'),
            $this->encryption->encrypt('5000', 'member_addresses.postal_code'),
            $this->encryption->encrypt('Namur', 'member_addresses.city'),
            $this->encryption->encrypt('Belgique', 'member_addresses.country'),
        ]);

        $provider = $this->createStub(SectionResponsableProvider::class);
        $provider->method('getResponsable')->willReturn($lead);

        $profile = $this->createMemberInSection('MEMBER2');
        $data = $this->buildService($provider)->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertNotNull($data['section_info']['responsable']);
        $this->assertCount(1, $data['section_info']['responsable']->addresses);
        $this->assertTrue($data['trombinoscope_enabled']);
    }

    public function testSectionInfoIncludesBadgeAssignmentsFromSectionStaff(): void
    {
        $this->pdo->exec("INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('CHEF', 'Chef', 'chief', 1)");
        $chiefFunctionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('CHIEF2')");
        $chiefMemberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$chiefMemberId, $this->scoutYearId, $this->encryption->encrypt('Marie', 'member_years.first_name'), $this->encryption->encrypt('Curie', 'member_years.last_name'), $this->encryption->encrypt('Loutre', 'member_years.totem')]);
        $chiefMemberYearId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)');
        $stmt->execute([$chiefMemberYearId, $chiefFunctionId, $this->sectionId]);

        $badgeId = $this->badgeRepository->create('Trésorier', false);
        $this->memberBadgeRepository->assign($chiefMemberYearId, $badgeId, null);

        $profile = $this->createMemberInSection();
        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertArrayHasKey('Trésorier', $data['section_info']['badge_assignments']);
        $holders = $data['section_info']['badge_assignments']['Trésorier'];
        $this->assertCount(1, $holders);
        $this->assertSame('Loutre', $holders[0]->getDisplayName());
    }

    public function testSectionInfoIncludesReferentHolders(): void
    {
        $referentBadgeId = $this->badgeRepository->create('Référent Meute A', false, $this->sectionId);

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('STAFFDU2', 'Staff dU', 50)");
        $staffBranchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('STAFFDU2', {$staffBranchId}, 'Staff dU')");

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('REFERENT1')");
        $referentMemberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$referentMemberId, $this->scoutYearId, $this->encryption->encrypt('Referent', 'member_years.first_name'), $this->encryption->encrypt('One', 'member_years.last_name'), $this->encryption->encrypt('Aigle', 'member_years.totem')]);
        $referentMemberYearId = (int) $this->pdo->lastInsertId();
        $this->memberBadgeRepository->assign($referentMemberYearId, $referentBadgeId, null);

        $profile = $this->createMemberInSection();
        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $referentHolders = $data['section_info']['referent_holders'];
        $this->assertCount(1, $referentHolders);
        $this->assertSame('Aigle', $referentHolders[0]->getDisplayName());
    }

    public function testSectionInfoIncludesNextEventWhenCalendarEnabled(): void
    {
        $event = new EventSummary(1, 'Grand jeu', 'Meute A', '2099-01-01', '2099-01-01');
        $lookup = $this->createStub(CalendarEventLookupInterface::class);
        $lookup->method('findEventsInWindow')->willReturn([$event]);

        $profile = $this->createMemberInSection();
        $data = $this->buildService(null, null, null, $lookup)->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertNotNull($data['section_info']['next_event']);
        $this->assertSame('Grand jeu', $data['section_info']['next_event']->title);
        $this->assertTrue($data['calendar_enabled']);
    }

    public function testSectionInfoNextEventIsNullWhenCalendarDisabled(): void
    {
        $profile = $this->createMemberInSection();
        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertNull($data['section_info']['next_event']);
        $this->assertFalse($data['calendar_enabled']);
    }

    public function testMassMailIsEmptyWhenNeitherSelfNorChief(): void
    {
        $massMailQuery = $this->createMock(MassMailQueryInterface::class);
        $massMailQuery->expects($this->never())->method('getRecentEmailsForMember');

        $profile = $this->createMemberInSection();
        $data = $this->buildService(null, $massMailQuery)->buildPageData($profile, $this->scoutYearId, false, false, Role::IDENTIFIED);

        $this->assertSame([], $data['recent_mass_mail_emails']);
    }

    public function testMassMailIsPopulatedForSelf(): void
    {
        $massMailQuery = $this->createStub(MassMailQueryInterface::class);
        $massMailQuery->method('getRecentEmailsForMember')->willReturn([['id' => 1, 'subject' => 'Sujet', 'sent_at' => '2026-01-01', 'section_name' => 'Meute A']]);

        $profile = $this->createMemberInSection();
        $data = $this->buildService(null, $massMailQuery)->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertCount(1, $data['recent_mass_mail_emails']);
    }

    public function testMassMailIsPopulatedForChiefEvenWhenNotSelf(): void
    {
        $massMailQuery = $this->createStub(MassMailQueryInterface::class);
        $massMailQuery->method('getRecentEmailsForMember')->willReturn([['id' => 1, 'subject' => 'Sujet', 'sent_at' => '2026-01-01', 'section_name' => 'Meute A']]);

        $profile = $this->createMemberInSection();
        $data = $this->buildService(null, $massMailQuery)->buildPageData($profile, $this->scoutYearId, false, true, Role::CHIEF);

        $this->assertCount(1, $data['recent_mass_mail_emails']);
    }

    public function testMemberDocumentsOnlyShownToSelfNeverToChief(): void
    {
        $profile = $this->createMemberInSection();
        $this->pdo->exec("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, owner_member_id) VALUES ('doc.pdf.enc', 'a.pdf', 'application/pdf', 10, 'identified', {$profile->memberId})");
        $fileId = (int) $this->pdo->lastInsertId();
        (new MemberDocumentRepository($this->pdo))->create($profile->memberId, $this->scoutYearId, 'Attestation', $fileId, null);

        $dataAsSelf = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $this->assertCount(1, $dataAsSelf['member_documents']);

        $dataAsChief = $this->buildService()->buildPageData($profile, $this->scoutYearId, false, true, Role::CHIEF);
        $this->assertSame([], $dataAsChief['member_documents']);
    }

    /**
     * Issue #1094: the member's own page lists the private documents of the
     * site's year and the two before it — whatever year of the sheet is
     * viewed —, newest first, each with its season. Older ones stay off this
     * page (the admin sheet still lists them), and nobody else's appear.
     */
    public function testMemberDocumentsCoverTheThreeSeasonsOfTheSitesYearWhateverSheetIsViewed(): void
    {
        $profile = $this->createMemberInSection();
        $year = [];
        foreach (['2022-2023', '2023-2024', '2024-2025', '2026-2027'] as $label) {
            [$start] = explode('-', $label);
            $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)')
                ->execute([$label, "{$start}-09-01", ((int) $start + 1) . '-08-31']);
            $year[$label] = (int) $this->pdo->lastInsertId();
        }
        $year['2025-2026'] = $this->scoutYearId;
        $this->publicYearSettings()->setInternal(
            \Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR,
            (string) $year['2026-2027']
        );

        $documents = new MemberDocumentRepository($this->pdo);
        $file = function (int $memberId): int {
            $this->pdo->prepare(
                "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, owner_member_id)
                 VALUES (?, 'a.pdf', 'application/pdf', 10, 'identified', ?)"
            )->execute([uniqid('doc', true) . '.pdf.enc', $memberId]);

            return (int) $this->pdo->lastInsertId();
        };
        $created = [];
        foreach (['2023-2024' => '2024-01-10', '2024-2025' => '2025-01-10', '2025-2026' => '2026-01-10',
            '2026-2027' => '2026-10-10'] as $label => $date) {
            $id = $documents->create(
                $profile->memberId,
                $year[$label],
                "Attestation {$label}",
                $file($profile->memberId),
                null
            );
            $this->pdo->prepare('UPDATE member_documents SET created_at = ? WHERE id = ?')
                ->execute([$date . ' 10:00:00', $id]);
            $created[$label] = $id;
        }
        // Same second, same season: the later id comes first.
        $twin = $documents->create(
            $profile->memberId,
            $year['2025-2026'],
            'Fiche santé',
            $file($profile->memberId),
            null
        );
        $this->pdo->prepare('UPDATE member_documents SET created_at = ? WHERE id = ?')
            ->execute(['2026-01-10 10:00:00', $twin]);
        // Somebody else's document in the window: never on this page.
        $other = $this->createMemberInSection('DESK2');
        $documents->create($other->memberId, $year['2026-2027'], 'Pas à moi', $file($other->memberId), null);

        $expected = [
            ['Attestation 2026-2027', '2026-2027'],
            ['Fiche santé', '2025-2026'],
            ['Attestation 2025-2026', '2025-2026'],
            ['Attestation 2024-2025', '2024-2025'],
        ];
        // The sheet of an older year shows the same list as the current one.
        foreach ([$this->scoutYearId, $year['2022-2023']] as $viewedYear) {
            $rows = $this->buildService()
                ->buildPageData($profile, $viewedYear, true, false, Role::IDENTIFIED)['member_documents'];
            $this->assertSame(
                $expected,
                array_map(static fn(array $row): array => [$row['document']->title, $row['year_label']], $rows)
            );
        }

        // The older one is kept, and still on the admin sheet's list.
        $this->assertCount(5, $this->memberDocumentService->listForMemberAllYears($profile->memberId));
        $this->assertNotNull($documents->findById($created['2023-2024']));

        // The window moves with the site's year.
        $this->publicYearSettings()->setInternal(
            \Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR,
            (string) $year['2024-2025']
        );
        $rows = $this->buildService()
            ->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED)['member_documents'];
        $this->assertSame(
            ['2024-2025', '2023-2024'],
            array_values(array_unique(array_column($rows, 'year_label')))
        );
    }

    /**
     * Unlike member_documents (self-only, no staff bypass), section
     * documents are staff-shared content — visible to both self and a
     * viewing chief/admin (module addendum).
     */
    public function testSectionDocumentsShownToBothSelfAndChiefButNotToAnUnrelatedIntendant(): void
    {
        $profile = $this->createMemberInSection();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_section_periods (member_id, section_id, scout_year_id, start_date) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$profile->memberId, $this->sectionId, $this->scoutYearId, '2025-09-01']);

        $this->sectionDocumentService->upload(
            $this->sectionId, $this->scoutYearId, 'content', 'text/plain', 'a.txt', 'Carnet de camp', null, null
        );

        $dataAsSelf = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $this->assertCount(1, $dataAsSelf['member_section_documents']);
        $this->assertSame('Carnet de camp', $dataAsSelf['member_section_documents'][0]['documents'][0]->title);

        $dataAsChief = $this->buildService()->buildPageData($profile, $this->scoutYearId, false, true, Role::CHIEF);
        $this->assertCount(1, $dataAsChief['member_section_documents']);

        $dataAsUnrelated = $this->buildService()->buildPageData($profile, $this->scoutYearId, false, false, Role::IDENTIFIED);
        $this->assertSame([], $dataAsUnrelated['member_section_documents']);
    }

    public function testGalleryAlbumsDegradesToEmptyWhenProviderIsNull(): void
    {
        $profile = $this->createMemberInSection();
        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertSame([], $data['gallery_albums']);
    }

    public function testGalleryAlbumsPopulatedWhenProviderProvided(): void
    {
        $provider = $this->createMock(GalleryAlbumProvider::class);
        $provider->expects($this->once())
            ->method('getAlbumsForMember')
            ->with(['LOU01'], '2025-2026', 6, Role::IDENTIFIED)
            ->willReturn([['id' => 1, 'title' => 'Camp', 'album_date' => '2026-01-01', 'cover_url' => null, 'url' => '/gallery/1']]);

        $profile = $this->createMemberInSection();
        $data = $this->buildService(null, null, $provider)->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertCount(1, $data['gallery_albums']);
    }

    /**
     * Issue #1539. A family opens every year's record of its member
     * (#1101), and the record of a year three seasons back used to list
     * that year's albums to a parent the gallery refuses them to. The page
     * hands the gallery the READER's role with the record's year, and the
     * gallery's own period rule decides (Tests\Modules\Gallery\Service\
     * GalleryMemberQueryServiceTest holds that half): nothing for the
     * parent, the usual display for an animateur of the family.
     */
    public function testAnOldRecordsAlbumsAreAskedForWithTheReadersRole(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2022-2023', '2022-09-01', '2023-08-31', 0)");
        $oldYearId = (int) $this->pdo->lastInsertId();
        $profile = $this->createMemberInSection();
        $this->pdo->prepare('UPDATE member_years SET scout_year_id = ? WHERE id = ?')->execute([$oldYearId, $profile->memberYearId]);
        $profile = $this->memberService->getMemberProfile($profile->memberYearId);

        $album = ['id' => 1, 'title' => 'Camp 2023', 'album_date' => '2023-07-01', 'cover_url' => null, 'url' => 'https://example.com/a'];
        $provider = $this->createStub(GalleryAlbumProvider::class);
        $provider->method('getAlbumsForMember')->willReturnCallback(
            static fn(array $codes, string $label, int $limit, Role $viewer): array =>
                $label === '2022-2023' && $viewer->hasAccess(Role::CHIEF) ? [$album] : []
        );

        $parent = $this->buildService(null, null, $provider)->buildPageData($profile, $oldYearId, true, false, Role::IDENTIFIED);
        $this->assertSame([], $parent['gallery_albums']);

        $animateur = $this->buildService(null, null, $provider)->buildPageData($profile, $oldYearId, true, true, Role::CHIEF);
        $this->assertSame([$album], $animateur['gallery_albums']);
    }

    /**
     * mass_mail_enabled/gallery_enabled let the template tell "module
     * enabled, nothing to show yet" (render the card with an empty-state
     * message) apart from "module disabled" (don't render the card at
     * all) — a plain empty array can't distinguish the two.
     */
    public function testMassMailAndGalleryEnabledFlagsReflectWhetherTheirProviderIsWired(): void
    {
        $profile = $this->createMemberInSection();

        $dataDisabled = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $this->assertFalse($dataDisabled['mass_mail_enabled']);
        $this->assertFalse($dataDisabled['gallery_enabled']);

        $massMailQuery = $this->createStub(MassMailQueryInterface::class);
        $massMailQuery->method('getRecentEmailsForMember')->willReturn([]);
        $galleryProvider = $this->createStub(GalleryAlbumProvider::class);
        $galleryProvider->method('getAlbumsForMember')->willReturn([]);

        $dataEnabled = $this->buildService(null, $massMailQuery, $galleryProvider)->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $this->assertTrue($dataEnabled['mass_mail_enabled']);
        $this->assertTrue($dataEnabled['gallery_enabled']);
        $this->assertSame([], $dataEnabled['recent_mass_mail_emails']);
        $this->assertSame([], $dataEnabled['gallery_albums']);
    }

    /**
     * The training path is SELF ONLY, and the boundary lives here rather
     * than in the template: a chief/admin viewing somebody else's page must
     * never have the data in the first place, so a later template edit
     * cannot leak it. Same posture as member_documents.
     *
     * This is the sharpest rule of the leadership module's member-page
     * block — MemberController::show() admits a chief onto this page, so
     * "the route authorized it" is not the same question as "this is their
     * own file".
     */
    public function testTheFormationPathIsResolvedOnlyForTheMemberThemselves(): void
    {
        $profile = $this->createMemberInSection();

        $view = new FormationPathView([], 'T2 atteint', 'T3', true);
        $provider = $this->createStub(FormationPathProvider::class);
        $provider->method('getFormationPath')->willReturn($view);

        $service = $this->buildService(null, null, null, null, $provider);

        $ownPage = $service->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $this->assertSame($view, $ownPage['formation_path']);

        // A chief d'unité looking at this member's page: authorized on the
        // route, and still not shown this.
        $staffView = $service->buildPageData($profile, $this->scoutYearId, false, true, Role::ADMIN);
        $this->assertNull($staffView['formation_path']);
    }

    public function testTheFormationPathIsAbsentWhenTheLeadershipModuleIsDisabled(): void
    {
        $profile = $this->createMemberInSection();

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertNull($data['formation_path']);
    }

    /**
     * Unlike the training path, the payment block is NOT self-only: a
     * treasurer looking at this page is exactly who gets asked "où en
     * est-elle ?" at the section's door, and the same block answers it.
     */
    public function testWhatIsStillOwedIsShownToTheMemberAndToStaff(): void
    {
        $profile = $this->createMemberInSection();

        $view = new MemberPaymentView('Cotisation 2025-2026', 3825, 3825, 0, '+++123/4567/89012+++', 'Unité', 'BE71 0961 2345 6769', 'https://x/qr');
        $provider = $this->createStub(MemberPaymentProvider::class);
        $provider->method('getOpenPayments')->willReturn([$view]);

        $service = $this->buildService(null, null, null, null, null, $provider);

        $ownPage = $service->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $this->assertSame([$view], $ownPage['open_payments']);

        $staffView = $service->buildPageData($profile, $this->scoutYearId, false, true, Role::ADMIN);
        $this->assertSame([$view], $staffView['open_payments']);
    }

    /**
     * A visitor the page did not clear for personal data never reaches
     * the provider at all — the block is not merely hidden in the
     * template.
     */
    public function testAVisitorWithoutPersonalAccessNeverReachesThePaymentProvider(): void
    {
        $profile = $this->createMemberInSection();

        $provider = $this->createMock(MemberPaymentProvider::class);
        $provider->expects($this->never())->method('getOpenPayments');

        $data = $this->buildService(null, null, null, null, null, $provider)
            ->buildPageData($profile, $this->scoutYearId, false, false, Role::IDENTIFIED);

        $this->assertSame([], $data['open_payments']);
    }

    public function testNothingIsOwedWhenTheFinanceModuleIsDisabled(): void
    {
        $profile = $this->createMemberInSection();

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertSame([], $data['open_payments']);
    }

    // ── addresses that bounce (roadmap IT-05) ─────────────────────────

    /**
     * Blocks the member's own address after two failures a week apart,
     * then lets a third bounce land afterwards — which is exactly what a
     * still-failing mailbox does, and what moves `last_seen_at` away from
     * `blocked_at`.
     */
    private function blockedMemberAddress(string $email): void
    {
        $t = new \DateTimeImmutable('2026-03-01 09:00:00');

        $this->bounceStates->recordSend($email, $t);
        $this->bounceStates->record(
            $email,
            BounceCategory::NoSuchAddress,
            BounceSeverity::Permanent,
            '5.1.1',
            $t->modify('+1 minute'),
            [$this->bounceStates->markerFor($email, $t->modify('+1 minute'))]
        );

        $this->bounceStates->recordSend($email, $t->modify('+7 days'));
        $state = $this->bounceStates->record(
            $email,
            BounceCategory::NoSuchAddress,
            BounceSeverity::Permanent,
            '5.1.1',
            $t->modify('+7 days +1 minute'),
            [$this->bounceStates->markerFor($email, $t->modify('+7 days +1 minute'))]
        );
        self::assertNotNull($state);
        $this->bounceStates->block($state->id, $t->modify('+7 days +2 minutes'));

        // Months later the mailbox is still refusing, and the module's
        // list path can still reach a blocked address — so `last_seen_at`
        // moves on while `blocked_at` does not.
        $this->bounceStates->recordSend($email, $t->modify('+6 months'));
        $this->bounceStates->record(
            $email,
            BounceCategory::NoSuchAddress,
            BounceSeverity::Permanent,
            '5.1.1',
            $t->modify('+6 months +1 minute'),
            [$this->bounceStates->markerFor($email, $t->modify('+6 months +1 minute'))]
        );
    }

    /**
     * **« Suspendue depuis le … » is the day of the block, not the day of
     * the last bounce.** `last_seen_at` moves with every refusal the
     * address goes on producing; `blocked_at` is written once. Read from
     * the wrong one, somebody cut off in March is told it happened today,
     * every day — and the super-admin page, which already falls back the
     * right way, would disagree with the member's own.
     */
    public function testTheSuspensionDateIsTheDayTheBlockWasPlaced(): void
    {
        $profile = $this->createMemberInSection();
        $email = 'rebond@example.com';
        $emailId = (new MemberEmailRepository($this->pdo, $this->encryption))->create(
            $profile->memberId,
            $email,
            \Core\Member\MemberEmail::SOURCE_MANUAL,
            \Core\Member\MemberEmail::STATUS_VALID,
            null,
            null
        );
        $this->blockedMemberAddress($email);

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, true, Role::IDENTIFIED);

        $this->assertTrue($data['member_email_bounces'][$emailId]['blocked'] ?? null);
        $this->assertSame(
            '2026-03-08',
            $data['member_email_bounces'][$emailId]['since']->format('Y-m-d'),
            'the date shown must be the block, not the newest refusal.'
        );
    }

    /**
     * Issue #1539, the read side. Desk replaced parent A's address with
     * B's this year; B opens last year's record, which still prints A's.
     * The card used to list A as the member's Desk address, with A's
     * suspension — and its buttons. It now lists neither A's state nor a
     * row the actions could name, and says where the current address is
     * managed. The current record is unchanged: B, with B's own state.
     */
    public function testAPastRecordBearingAFormerAddressShowsNoneOfThatAddresssState(): void
    {
        $profile = $this->createMemberInSection();
        $setEmail = $this->pdo->prepare('UPDATE member_years SET email_encrypted = ?, email_blind_index = ? WHERE id = ?');
        $setEmail->execute([
            $this->encryption->encrypt('parent-a@example.org', 'member_years.email'),
            $this->encryption->blindIndex('parent-a@example.org', 'email'),
            $profile->memberYearId,
        ]);
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2026-2027', '2026-09-01', '2027-08-31', 0)");
        $newYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $profile->memberId,
            $newYearId,
            $this->encryption->encrypt('Jean', 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt('parent-b@example.org', 'member_years.email'),
            $this->encryption->blindIndex('parent-b@example.org', 'email'),
        ]);
        $currentMemberYearId = (int) $this->pdo->lastInsertId();
        $this->blockedMemberAddress('parent-a@example.org');
        $oldRecord = $this->memberService->getMemberProfile($profile->memberYearId);
        $this->assertSame('parent-a@example.org', $oldRecord->email, 'premise: the old record prints A');

        $old = $this->buildService()->buildPageData($oldRecord, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertSame([], array_map(static fn($row) => $row->email, $old['member_emails']));
        $this->assertSame([], $old['member_email_bounces']);
        $this->assertSame([], $old['member_email_group_mail_unsubscribed']);
        $this->assertSame(
            ['email' => 'parent-a@example.org', 'current_member_year_id' => $currentMemberYearId],
            $old['member_email_former_desk']
        );

        $current = $this->buildService()->buildPageData(
            $this->memberService->getMemberProfile($currentMemberYearId), $newYearId, true, false, Role::IDENTIFIED
        );
        $this->assertSame(['parent-b@example.org'], array_map(static fn($row) => $row->email, $current['member_emails']));
        $this->assertNull($current['member_email_former_desk']);
    }

    /**
     * A past record whose address is still the member's is the card it
     * always was — the address listed, with its own state.
     */
    public function testAPastRecordBearingTheCurrentAddressIsUnchanged(): void
    {
        $profile = $this->createMemberInSection();
        $this->pdo->prepare('UPDATE member_years SET email_encrypted = ?, email_blind_index = ? WHERE id = ?')->execute([
            $this->encryption->encrypt('parent@example.org', 'member_years.email'),
            $this->encryption->blindIndex('parent@example.org', 'email'),
            $profile->memberYearId,
        ]);
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2026-2027', '2026-09-01', '2027-08-31', 0)");
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $profile->memberId,
            (int) $this->pdo->lastInsertId(),
            $this->encryption->encrypt('Jean', 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt('Parent@Example.org', 'member_years.email'),
            $this->encryption->blindIndex('parent@example.org', 'email'),
        ]);
        $this->blockedMemberAddress('parent@example.org');

        $data = $this->buildService()->buildPageData(
            $this->memberService->getMemberProfile($profile->memberYearId), $this->scoutYearId, true, false, Role::IDENTIFIED
        );

        $this->assertNull($data['member_email_former_desk']);
        $this->assertSame(['parent@example.org'], array_map(static fn($row) => $row->email, $data['member_emails']));
        $this->assertTrue($data['member_email_bounces'][0]['blocked'] ?? null);
    }

    // --- Documents officiels (module official_documents, §44) ---

    /**
     * The block is the member's own, and `$isSelf` is what decides it —
     * never `$showPersonal`, which admits a chief. §44.1 of the functional
     * specification makes that an interdiction rather than a preference:
     * what the site would show a staff member is an unsigned draft, so
     * reading it means believing a version that has no value.
     *
     * The chief in this test is a chief of everything (`$isChiefOrAbove`
     * true, role admin) and still gets nothing, which is the whole point.
     */
    public function testTheOfficialDocumentsBlockIsTheMembersOwnAndNoChiefSeesIt(): void
    {
        $profile = $this->createMemberInSection();
        $service = $this->buildService(officialDocuments: new FakeOfficialDocumentsProvider());

        $own = $service->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $chief = $service->buildPageData($profile, $this->scoutYearId, false, true, Role::ADMIN);

        $this->assertInstanceOf(OfficialDocumentsSummary::class, $own['official_documents']);
        $this->assertNull($chief['official_documents'], 'no staff view of these documents, ever');
    }

    /**
     * Module disabled — the composition root passes null — and the page is
     * the one from before: no block, no empty card, no error (§7.5).
     */
    public function testThePageIsUnchangedWhenTheModuleIsAbsent(): void
    {
        $profile = $this->createMemberInSection();

        $data = $this->buildService()->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertArrayHasKey('official_documents', $data);
        $this->assertNull($data['official_documents']);
    }

    /**
     * The provider is asked about the member it was shown, by both
     * identifiers: the page's URLs hang off the member-year, anything
     * stored hangs off the persistent member.
     */
    public function testBothIdentifiersReachTheProvider(): void
    {
        $profile = $this->createMemberInSection();
        $provider = new FakeOfficialDocumentsProvider();

        $this->buildService(officialDocuments: $provider)
            ->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);

        $this->assertSame([$profile->memberYearId, $profile->memberId], $provider->asked);
    }

    /**
     * Issue #1932: a temporary member is `$isSelf` without being the family,
     * and the provider is told so — the health sheet is not drawn for them.
     */
    public function testTheProviderIsToldWhenTheViewerIsNotTheFamily(): void
    {
        $profile = $this->createMemberInSection();
        $provider = new FakeOfficialDocumentsProvider();
        $service = $this->buildService(officialDocuments: $provider);

        $service->buildPageData($profile, $this->scoutYearId, true, false, Role::IDENTIFIED);
        $this->assertTrue($provider->healthSheetOpen);

        $service->buildPageData($profile, $this->scoutYearId, true, false, Role::ADMIN, false);
        $this->assertFalse($provider->healthSheetOpen);
    }
}

/**
 * The module's contract, implemented here rather than mocked: what this test
 * cares about is WHO is asked and whether anything comes back, and a hand
 * double says that in less space than an expectation script.
 */
final class FakeOfficialDocumentsProvider implements MemberOfficialDocumentsProvider
{
    /** @var list<int> */
    public array $asked = [];

    public ?bool $healthSheetOpen = null;

    public function summaryFor(int $memberYearId, int $memberId, bool $healthSheetOpen = true): OfficialDocumentsSummary
    {
        $this->asked = [$memberYearId, $memberId];
        $this->healthSheetOpen = $healthSheetOpen;

        return new OfficialDocumentsSummary(
            [new DocumentLink('Autorisation parentale', '', '/members/' . $memberYearId . '/autorisation-parentale')],
            'Un document imprimé mais non signé n\'a aucune valeur.'
        );
    }
}
