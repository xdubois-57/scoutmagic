<?php

declare(strict_types=1);

namespace Tests\Modules\MassMail\Service;

use Modules\MassMail\Repository\ContactRepository;

use Modules\MassMail\Service\AddressReactivationService;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Import\FunctionRepository;
use Core\Import\ImportJournalRepository;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberEmailService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\ScoutYear\ScoutYearResolver;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Modules\MassMail\Repository\AudienceRepository;
use Modules\MassMail\Repository\Email;
use Modules\MassMail\Repository\EmailAttachmentRepository;
use Modules\MassMail\Repository\EmailRepository;
use Modules\MassMail\Repository\MailingListRepository;
use Modules\MassMail\Repository\MemberResolutionRepository;
use Modules\MassMail\Repository\Delivery;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\TargetRepository;
use Modules\MassMail\Repository\SuppressedAddressRepository;
use Modules\MassMail\Service\MailingListService;
use Modules\MassMail\Api\MassMailException;
use Modules\MassMail\Service\MassMailService;
use Modules\MassMail\Service\MergeRenderer;
use Modules\MassMail\Service\SenderAuthorization;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\MassMail\MassMailTestHelper;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MassMailServiceTest extends TestCase
{
    private \PDO $pdo;
    private MassMailService $service;
    private DeliveryRepository $deliveryRepository;
    private TargetRepository $targetRepository;
    private AudienceRepository $audienceRepository;
    private SuppressedAddressRepository $suppressedAddressRepository;
    private ImportJournalRepository $importJournalRepository;
    private int $scoutYearId;
    private int $sectionId;
    private int $otherSectionId;
    private SenderAuthorization $unrestricted;
    private ScoutYearResolver $scoutYearResolver;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        MassMailTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
);
        $memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository($connection, $encryption)
);

        $this->deliveryRepository = new DeliveryRepository($this->pdo, $encryption);
        $this->targetRepository = new TargetRepository($this->pdo);
        $this->importJournalRepository = new ImportJournalRepository($this->pdo);
        $emailRepository = new EmailRepository($this->pdo);
        $this->scoutYearResolver = new ScoutYearResolver(
            new ScoutYearService($this->pdo),
            new SettingService(new SettingRepository($this->pdo)),
            new MemberYearRepository($this->pdo)
        );
        $listService = new MailingListService(
            new MailingListRepository($this->pdo),
            new MemberResolutionRepository($this->pdo, $encryption),
            $sectionService,
            new FunctionRepository($this->pdo),
            null,
            null,
            null,
            null,
            null,
            $this->scoutYearResolver
        );

        $this->audienceRepository = new AudienceRepository($this->pdo, $encryption);
        $this->suppressedAddressRepository = new SuppressedAddressRepository($this->pdo);
        $this->service = new MassMailService(
            $emailRepository,
            $this->deliveryRepository,
            $this->targetRepository,
            new EmailAttachmentRepository($this->pdo),
            new FileRepository($this->pdo),
            $listService,
            $memberService,
            $this->buildMemberEmailService($encryption, $sectionService, $memberService),
            $sectionService,
            $this->siteMailService(),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new HtmlSanitizer(),
            new ScoutYearService($this->pdo),
            $this->importJournalRepository,
            sys_get_temp_dir(),
            $this->audienceRepository,
            new MemberResolutionRepository($this->pdo, $encryption),
            $this->suppressedAddressRepository,
            new MergeRenderer()
        );

        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', {$branchId}, 'Meute A')");
        $this->sectionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU02', {$branchId}, 'Meute B')");
        $this->otherSectionId = (int) $this->pdo->lastInsertId();

        $this->unrestricted = new SenderAuthorization(true, [], null);

        // « Anciens » resolves its own reference year rather than reading
        // the submitted one, so pin the public year instead of letting the
        // date fallback make these tests depend on the day they run.
        (new SettingService(new SettingRepository($this->pdo)))->register(
            ScoutYearResolver::SETTING_PUBLIC_YEAR,
            (string) $this->scoutYearId,
            'number',
            'Année scoute courante',
            'Description.'
        );
    }

    /**
     * Same wiring as setUp(), with a caller-supplied (usually capturing)
     * MailService mock instead of the default inert one.
     */
    private function buildServiceWithMailService(MailService $mailServiceMock): MassMailService
    {
        $connection = Connection::withPdo($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
);
        $memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository($connection, $encryption)
);
        $listService = new MailingListService(
            new MailingListRepository($this->pdo),
            new MemberResolutionRepository($this->pdo, $encryption),
            $sectionService,
            new FunctionRepository($this->pdo),
            null,
            null,
            null,
            null,
            null,
            $this->scoutYearResolver
        );

        return new MassMailService(
            new EmailRepository($this->pdo),
            $this->deliveryRepository,
            $this->targetRepository,
            new EmailAttachmentRepository($this->pdo),
            new FileRepository($this->pdo),
            $listService,
            $memberService,
            $this->buildMemberEmailService($encryption, $sectionService, $memberService),
            $sectionService,
            $mailServiceMock,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new HtmlSanitizer(),
            new ScoutYearService($this->pdo),
            $this->importJournalRepository,
            sys_get_temp_dir(),
            new AudienceRepository($this->pdo, $encryption),
            new MemberResolutionRepository($this->pdo, $encryption),
            new SuppressedAddressRepository($this->pdo),
            new MergeRenderer(),
            actions: new \Core\Security\AccountActionLog($this->pdo)
        );
    }

    /**
     * A mail service that answers the one question the service asks it
     * outside of send(): what the site's own From is, for a section that
     * has none. An unconfigured mock answers [] there, which is not a
     * shape that method ever returns.
     */
    private function siteMailService(): MailService
    {
        $mailService = $this->createStub(MailService::class);
        $mailService->method('getDefaultSender')
            ->willReturn(['address' => 'unite@test.be', 'name' => 'Test Unité']);

        return $mailService;
    }

    private function buildMemberEmailService(EncryptionService $encryption, SectionService $sectionService, MemberService $memberService): MemberEmailService
    {
        return new MemberEmailService(
            new MemberEmailRepository($this->pdo, $encryption),
            $this->createStub(MailService::class),
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $this->createStub(\Twig\Environment::class)),
            new JournalService(new JournalRepository($this->pdo)),
            $sectionService,
            $memberService,
            new ScoutYearService($this->pdo),
            'https://example.test',
            'Test Unité'
        );
    }

    private function createMemberWithEmail(?string $email, bool $consent = true, ?int $scoutYearId = null): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index, unit_mail_consent, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $memberId, $scoutYearId ?? $this->scoutYearId,
            $encryption->encrypt('John', 'member_years.first_name'), $encryption->encrypt('Doe', 'member_years.last_name'),
            $email !== null ? $encryption->encrypt($email, 'member_years.email') : null,
            $email !== null ? $encryption->blindIndex($email, 'email') : null,
            $consent ? 1 : 0,
        ]);

        return $memberId;
    }

    private function createDraft(?SenderAuthorization $authorization = null): Email
    {
        return $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId], null, $authorization ?? $this->unrestricted
        );
    }

    public function testCreateDraftSanitizesBodyHtml(): void
    {
        $email = $this->service->createDraft(
            'Sujet', '<p>Bonjour</p><script>alert(1)</script>', $this->sectionId,
            Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null, [$this->scoutYearId], null, $this->unrestricted
        );

        $this->assertStringNotContainsString('<script>', $email->bodyHtml);
        $this->assertStringContainsString('Bonjour', $email->bodyHtml);
    }

    public function testCreateDraftRequiresAtLeastOneScoutYear(): void
    {
        $this->expectException(MassMailException::class);
        $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [], null, $this->unrestricted
        );
    }

    public function testMoveToTestOnlyAllowedFromDraft(): void
    {
        $email = $this->createDraft();
        $test = $this->service->moveToTest($email->id, null);
        $this->assertSame(Email::STATUS_TEST, $test->status);

        $this->expectException(MassMailException::class);
        $this->service->moveToTest($email->id, null);
    }

    public function testBackToDraftOnlyAllowedFromTest(): void
    {
        $email = $this->createDraft();

        $this->expectException(MassMailException::class);
        $this->service->backToDraft($email->id, null);
    }

    public function testSendingCannotGoBackToDraft(): void
    {
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $started = $this->service->startSending($email->id, null);
        // Nobody to write to here, so the send is finished at once — and a
        // started send stays out of reach of « brouillon » either way.
        $this->assertSame(Email::STATUS_SENT, $started->status);

        $this->expectException(MassMailException::class);
        $this->service->backToDraft($email->id, null);
    }

    public function testStartSendingOnlyAllowedFromTest(): void
    {
        $email = $this->createDraft();

        $this->expectException(MassMailException::class);
        $this->service->startSending($email->id, null);
    }

    public function testStartSendingFreezesRecipientsAndMarksInvalidAddressesAsErrorImmediately(): void
    {
        $this->createMemberWithEmail('valid@test.be');
        $this->createMemberWithEmail(null); // no address at all
        $this->createMemberWithEmail('not-an-email'); // invalid format

        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        // One message — a message always has an address — and three
        // targets: the two members without a usable address are targets
        // left without any message (« Non envoyée »), never an error
        // message with no address (issue #999).
        $counts = $this->service->getStatusCounts($email->id);
        $this->assertSame(['pending' => 1, 'sent' => 0, 'error' => 0, 'unknown' => 0, 'deferred' => 0, 'total' => 1], $counts);
        $this->assertSame(3, $this->service->getTargetCount($email->id));
        $tracking = $this->service->getTrackingData($email->id);
        $this->assertSame(2, $tracking['targets_without_message']);
        $this->assertCount(2, $tracking['unsent']);
    }

    // ── One journal line per copy ───────────────────────────────────────

    /**
     * The report this was built for: an email to seven people, one copy
     * that never left, and « aucune trace nulle part ». The row refused
     * at freeze time is created straight in `error` and never reaches
     * Task\SendBatchHandler, so before this it passed through no code
     * that wrote anything down — the only record of it was one cell of
     * one column on the tracking page.
     */
    public function testACopyRefusedBeforeItIsEvenAttemptedLeavesAJournalLine(): void
    {
        $this->createMemberWithEmail('valid@test.be');
        $this->createMemberWithEmail(null);

        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        $refused = $this->journalEntries('target_not_sent');
        $this->assertCount(1, $refused);
        $this->assertSame('error', $refused[0]['level'], 'The tracking page calls this « Non envoyée »; the journal an error.');
        $this->assertStringContainsString('Adresse invalide', $refused[0]['description']);

        $context = json_decode((string) $refused[0]['context'], true);
        $this->assertSame($email->id, $context['email_id']);
        $this->assertNotNull($context['target_id']);
        $this->assertNotNull($context['member_id']);
    }

    /**
     * A file row whose every address is unsubscribed produces no message
     * (§2.3 — a message always has an address), and that is written down:
     * the journal names the line, the tracking page shows it « Aucune
     * adresse valide ».
     */
    public function testAFileRowLeftWithoutAnyAddressIsWrittenDownAsWellAsShown(): void
    {
        $this->suppressedAddressRepository->suppress('optout@test.be');
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'optout@test.be', 'data' => ['Email' => 'optout@test.be']],
        ]);

        $email = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        $refused = $this->journalEntries('merge_row_not_sent');
        $this->assertCount(1, $refused);
        $this->assertStringContainsString('ligne 2 du fichier', $refused[0]['description']);
        $this->assertSame(0, $this->service->getStatusCounts($email->id)['total']);
        $this->assertSame([['label' => 'Adresse du fichier', 'row_index' => 2]], $this->service->getTrackingData($email->id)['unsent']);
    }

    /**
     * Before the freeze no file row has a message or a target yet, so a
     * draft or test mail merge opened on its tracking page must not list
     * every row of its file as unsent.
     */
    public function testATrackingPageBeforeTheFreezeListsNoFileRowAsUnsent(): void
    {
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'row@test.be', 'data' => ['Email' => 'row@test.be']],
        ]);

        $email = $this->createMergeDraft($audienceId);
        $this->assertSame([], $this->service->getTrackingData($email->id)['unsent'], 'Draft');

        $this->service->moveToTest($email->id, null);
        $this->assertSame([], $this->service->getTrackingData($email->id)['unsent'], 'Test');
    }

    /**
     * SECURITY.md §11 — no e-mail address ever appears in a journal
     * entry. This is the rule the whole feature runs closest to: the
     * natural way to make a per-copy line searchable is to write the
     * address into it, and that is precisely what must not happen.
     * `member_id` is the only personal reference allowed, and the
     * address-only recipients carry none at all.
     */
    public function testNoRecipientAddressEverReachesTheJournal(): void
    {
        $this->suppressedAddressRepository->suppress('optout@test.be');
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'optout@test.be', 'data' => ['Email' => 'optout@test.be']],
        ]);

        $email = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        $stmt = $this->pdo->query('SELECT description, context FROM event_log');
        $rows = $stmt !== false ? (string) json_encode($stmt->fetchAll(\PDO::FETCH_ASSOC)) : '';
        $this->assertStringNotContainsString('optout@test.be', $rows);
        $this->assertStringNotContainsString('optout', $rows);
    }

    /**
     * `/admin/journal`'s search box matches `description` and nothing
     * else (Core\Journal\JournalRepository::buildFilters()), so an id
     * that lives only in the JSON context is an id nobody can search on.
     * Searching one mailing has to return its whole story — start, every
     * copy, end.
     */
    public function testOneSearchOnTheEmailIdFindsTheWholeStory(): void
    {
        $this->createMemberWithEmail('valid@test.be');
        $this->createMemberWithEmail(null);

        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        $stmt = $this->pdo->prepare('SELECT event_type FROM event_log WHERE description LIKE ?');
        $stmt->execute(['%#' . $email->id . '%']);
        $found = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertContains('email_sending_started', $found);
        $this->assertContains('target_not_sent', $found);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function journalEntries(string $type): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM event_log WHERE event_type = ? ORDER BY id');
        $stmt->execute([$type]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    // ── How many this would reach, asked before it is sent ──────────────

    public function testTheCountCountsMessagesAndNamesTheMembersApart(): void
    {
        // « Lancer l'envoi ? » on its own is a question about an unknown
        // quantity, and 42 versus 400 is the difference between one
        // section and the whole unit. Two siblings on one family address
        // are one message there and two members (issue #999).
        $this->createMemberWithEmail('un@test.be');
        $this->createMemberWithEmail('famille@test.be');
        $this->createMemberWithEmail('Famille@test.be');

        $email = $this->createDraft();

        $this->assertSame(
            ['count' => 2, 'kind' => 'messages', 'members' => 3, 'rows' => null],
            $this->service->estimateRecipientCount($email->id)
        );
    }

    /**
     * The estimate reads a member's Desk address the way the freeze does:
     * group-mail suppression and inactive rows exclude it independently of
     * the login permission, and a pending `manual` row standing there does
     * not (issue #2143).
     */
    public function testTheEstimateReadsADeskAddressLikeTheSend(): void
    {
        $this->createMemberWithEmail('reactive@test.be');
        $this->suppressedAddressRepository->suppress('reactive@test.be');
        $email = $this->createDraft();
        $this->assertSame(0, $this->service->estimateRecipientCount($email->id)['count'], 'Unsubscribed, still valid for login');

        $inactive = $this->createMemberWithEmail('inactif@test.be');
        $memberEmails = new MemberEmailRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $memberEmails->markInactive($memberEmails->findOrCreateDeskOverride($inactive, 'inactif@test.be')->id);
        $this->assertSame(0, $this->service->estimateRecipientCount($email->id)['count'], 'Inactif');

        // A manual row the member added at their Desk address and never
        // confirmed is the row the freeze takes for it, and holds nothing
        // back: Desk vouches for the address.
        $pending = $this->createMemberWithEmail('attente@test.be');
        $memberEmails->create(
            $pending, 'attente@test.be', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_PENDING, null, null
        );
        $estimate = $this->service->estimateRecipientCount($email->id);
        $this->assertSame(1, $estimate['count'], 'Pending manual row at the Desk address');
        $this->assertSame(3, $estimate['members']);

        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);
        $this->assertCount($estimate['count'], $this->deliveryRepository->findByEmailId($email->id));
    }

    public function testAMemberWithNoUsableAddressIsStillSomebodyTheListDesignates(): void
    {
        // The count answers "who is this going to?". A member the list
        // resolves to is part of that answer whether or not the send will
        // later find an address for them — leaving them out would make the
        // number quietly disagree with the list the manager picked.
        $this->createMemberWithEmail('valide@test.be');
        $this->createMemberWithEmail(null);

        $estimate = $this->service->estimateRecipientCount($this->createDraft()->id);
        $this->assertSame(2, $estimate['members']);
        $this->assertSame(1, $estimate['count'], 'and one message: nothing can go to the other');
    }

    public function testAnEmptyListCountsZeroRatherThanFailing(): void
    {
        $this->assertSame(
            ['count' => 0, 'kind' => 'messages', 'members' => 0, 'rows' => null],
            $this->service->estimateRecipientCount($this->createDraft()->id)
        );
    }

    public function testTheCountIsReResolvedRatherThanFrozenWithTheEmail(): void
    {
        // The list behind an email is live: a count taken when the dialog
        // was opened is a count from before somebody else edited it.
        $email = $this->createDraft();
        $this->assertSame(0, $this->service->estimateRecipientCount($email->id)['count']);

        $this->createMemberWithEmail('tardif@test.be');

        $this->assertSame(1, $this->service->estimateRecipientCount($email->id)['count']);
    }

    public function testAnUnknownEmailHasNoCount(): void
    {
        $this->expectException(MassMailException::class);
        $this->service->estimateRecipientCount(9999);
    }

    public function testCheckAndMarkSentIfCompleteTransitionsOnceNoPendingRemain(): void
    {
        $memberId = $this->createMemberWithEmail('valid@test.be');
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $sending = $this->service->startSending($email->id, null);

        $deliveries = $this->deliveryRepository->findByEmailId($sending->id);
        $this->deliveryRepository->recordSendSuccess($deliveries[0]->id);

        $this->service->checkAndMarkSentIfComplete($sending->id);

        $updated = $this->service->findById($sending->id);
        $this->assertSame(Email::STATUS_SENT, $updated->status);
        $this->assertNotNull($updated->sentAt);
    }

    /**
     * **The end of a sending says what it came to** (issue #1495). Ending is
     * not succeeding: the line used to read « envoi terminé » whether every
     * message left or none did. Counts, never an address; a `warning` once a
     * message failed.
     */
    public function testTheEndOfASendingJournalsItsCountsAndWarnsWhenAMessageFailed(): void
    {
        $this->createMemberWithEmail('un@test.be');
        $this->createMemberWithEmail('deux@test.be');
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $sending = $this->service->startSending($email->id, null);

        $deliveries = $this->deliveryRepository->findByEmailId($sending->id);
        $this->deliveryRepository->recordSendSuccess($deliveries[0]->id);
        $this->deliveryRepository->recordSendFailure($deliveries[1], 'relais refusé');

        $this->service->checkAndMarkSentIfComplete($sending->id);

        $entries = $this->journalEntries('email_sent');
        $this->assertCount(1, $entries);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertSame(
            ['email_id' => $sending->id, 'sent' => 1, 'errors' => 1, 'total' => 2],
            json_decode((string) $entries[0]['context'], true)
        );
        $this->assertStringContainsString('1 message(s) en erreur sur 2', (string) $entries[0]['description']);
        $this->assertStringNotContainsString('@', (string) $entries[0]['description'] . (string) $entries[0]['context']);
    }

    /** A sending that left whole is unchanged — `info`, and the counts say so. */
    public function testTheEndOfASendingWithoutErrorStaysAnInfoLine(): void
    {
        $this->createMemberWithEmail('un@test.be');
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $sending = $this->service->startSending($email->id, null);
        $this->deliveryRepository->recordSendSuccess($this->deliveryRepository->findByEmailId($sending->id)[0]->id);

        $this->service->checkAndMarkSentIfComplete($sending->id);

        $entries = $this->journalEntries('email_sent');
        $this->assertCount(1, $entries);
        $this->assertSame('info', $entries[0]['level']);
        $this->assertStringEndsWith(' : envoi terminé', (string) $entries[0]['description']);
        $this->assertSame(
            ['email_id' => $sending->id, 'sent' => 1, 'errors' => 0, 'total' => 1],
            json_decode((string) $entries[0]['context'], true)
        );
    }

    public function testResendPutsASentEmailBackToSendingAndIncrementsAttempts(): void
    {
        $this->createMemberWithEmail('valid@test.be');
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $sending = $this->service->startSending($email->id, null);

        $deliveries = $this->deliveryRepository->findByEmailId($sending->id);
        $this->deliveryRepository->recordSendSuccess($deliveries[0]->id);
        $this->service->checkAndMarkSentIfComplete($sending->id);
        $this->assertSame(Email::STATUS_SENT, $this->service->findById($sending->id)->status);

        $this->service->resendDelivery($deliveries[0]->id, null);

        $resent = $this->deliveryRepository->findById($deliveries[0]->id);
        $this->assertSame(Delivery::STATUS_PENDING, $resent->status);
        $this->assertSame(2, $resent->attempts); // 1 from the original send, +1 from resend

        $this->assertSame(Email::STATUS_SENDING, $this->service->findById($sending->id)->status);
    }

    /**
     * Issue #1437: « Renvoyer » to an address that unsubscribed since is
     * refused, says why, and puts nothing back in the queue. Reactivated
     * (#1032), the same message can be resent.
     */
    public function testResendToAnUnsubscribedAddressIsRefusedUntilItIsReactivated(): void
    {
        $this->createMemberWithEmail('gone@test.be');
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $sending = $this->service->startSending($email->id, null);
        $delivery = $this->deliveryRepository->findByEmailId($sending->id)[0];
        $this->deliveryRepository->recordSendSuccess($delivery->id);
        $this->suppressedAddressRepository->suppress('gone@test.be');

        try {
            $this->service->resendDelivery($delivery->id, null);
            $this->fail('a resend to an unsubscribed address must be refused');
        } catch (MassMailException $e) {
            $this->assertStringContainsString('désinscrite', $e->getMessage());
        }
        $this->assertSame(Delivery::STATUS_SENT, $this->deliveryRepository->findById($delivery->id)?->status);
        $this->assertSame([], $this->journalEntries('delivery_resent'));

        $this->suppressedAddressRepository->reactivate('gone@test.be');
        $this->service->resendDelivery($delivery->id, null);
        $this->assertSame(Delivery::STATUS_PENDING, $this->deliveryRepository->findById($delivery->id)?->status);
    }

    // --- Mail merge (Excel audience — ARCHITECTURE.md §8.61) ---

    /**
     * @param array<int, array{member_id: ?int, email: ?string, data: array<string, string>}> $rows
     */
    private function createAudience(array $rows, ?int $createdBy = null): int
    {
        $columns = $rows !== [] ? array_keys($rows[0]['data']) : ['Prenom'];
        $audienceId = $this->audienceRepository->createAudience('test.xlsx', 'Feuille1', $columns, count($rows), $createdBy);
        foreach ($rows as $index => $row) {
            $this->audienceRepository->createRow($audienceId, $index + 2, $row['member_id'], $row['email'], $row['data']);
        }
        return $audienceId;
    }

    private function createMergeDraft(int $audienceId, ?SenderAuthorization $authorization = null, ?int $createdBy = null): Email
    {
        return $this->service->createDraft(
            'Infos pour {{Prenom}}', '<p>Cher {{Prenom}}, montant : {{Montant}} €</p>', $this->sectionId,
            Email::LIST_TYPE_MAIL_MERGE, null, null, [], $createdBy, $authorization ?? $this->unrestricted, $audienceId
        );
    }

    public function testCreateMergeDraftRequiresAnAudience(): void
    {
        $this->expectException(MassMailException::class);
        $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_MAIL_MERGE, null, null,
            [], null, $this->unrestricted, null
        );
    }

    public function testCreateMergeDraftStoresAudienceAndIgnoresScoutYears(): void
    {
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'a@test.be', 'data' => ['Email' => 'a@test.be', 'Prenom' => 'A', 'Montant' => '10']],
        ]);

        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_MAIL_MERGE, null, null,
            [$this->scoutYearId], null, $this->unrestricted, $audienceId
        );

        $this->assertSame($audienceId, $email->audienceId);
        // The file, not a scout year, defines the audience.
        $this->assertSame([], $email->scoutYearIds);
    }

    public function testMergeAudienceOfSomeoneElseIsRefusedForANonChefDUnite(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new \Core\Security\UserAccountRepository($this->pdo, $encryption);
        $ownerId = $accounts->create('owner@test.be')->id;
        $otherId = $accounts->create('other@test.be')->id;

        $audienceId = $this->createAudience(
            [['member_id' => null, 'email' => 'a@test.be', 'data' => ['Email' => 'a@test.be']]],
            $ownerId
        );
        $restricted = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);

        // The importer themselves may use it…
        $this->createMergeDraft($audienceId, $restricted, $ownerId);

        // …someone else (non chef d'unité) may not.
        $this->expectException(MassMailException::class);
        $this->createMergeDraft($audienceId, $restricted, $otherId);
    }

    public function testStartSendingFreezesMergeRowsPerRowNotPerList(): void
    {
        $memberId = $this->createMemberWithEmail('member@test.be');
        $audienceId = $this->createAudience([
            ['member_id' => $memberId, 'email' => null, 'data' => ['Tiers' => 'D1', 'Prenom' => 'Louis', 'Montant' => '145']],
            ['member_id' => null, 'email' => 'ext1@test.be; ext2@test.be', 'data' => ['Tiers' => '', 'Prenom' => 'Emma', 'Montant' => '80']],
        ]);

        $email = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        $deliveries = $this->deliveryRepository->findByEmailId($email->id);
        $this->assertCount(3, $deliveries);
        $links = $this->deliveryRepository->findTargetIdsByEmail($email->id);

        // The Tiers row: one target for that member, one message linked to it.
        $targets = $this->targetRepository->findByEmailId($email->id);
        $this->assertCount(1, $targets);
        $this->assertSame($memberId, $targets[0]->memberId);
        $this->assertSame($this->scoutYearId, $targets[0]->scoutYearId);
        $this->assertNotNull($targets[0]->audienceRowId);

        $memberMessage = $deliveries[0];
        $this->assertSame('member@test.be', $memberMessage->emailAddress);
        $this->assertSame($targets[0]->audienceRowId, $memberMessage->audienceRowId);
        $this->assertSame([$targets[0]->id], $links[$memberMessage->id]);
        $this->assertSame(Delivery::STATUS_PENDING, $memberMessage->status);

        // The row without a Tiers: one message per address, no target.
        $external = array_slice($deliveries, 1);
        $this->assertSame(['ext1@test.be', 'ext2@test.be'], array_map(fn(Delivery $d) => $d->emailAddress, $external));
        foreach ($external as $delivery) {
            $this->assertArrayNotHasKey($delivery->id, $links);
            $this->assertNull($delivery->memberEmailId);
            $this->assertNotNull($delivery->audienceRowId);
            $this->assertSame(Delivery::STATUS_PENDING, $delivery->status);
        }
    }

    public function testReactivationAffectsFutureFreeAddressSendsButNeverAnExistingFreeze(): void
    {
        $this->suppressedAddressRepository->suppress('optout@test.be');
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'optout@test.be', 'data' => ['Email' => 'optout@test.be']],
            ['member_id' => null, 'email' => 'ok@test.be', 'data' => ['Email' => 'ok@test.be']],
        ]);
        $first = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($first->id, null);
        $this->service->startSending($first->id, null);
        $frozen = $this->deliveryRepository->findByEmailId($first->id);
        $this->assertSame(['ok@test.be'], array_column($frozen, 'emailAddress'));

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $reactivation = new \Core\Member\EmailAddressReactivationService(
            new MemberEmailRepository($this->pdo, $encryption), $journal,
            new AddressReactivationService($this->pdo, new ContactRepository($this->pdo, $encryption),
                $this->suppressedAddressRepository, $journal)
        );
        $reactivation->reactivate('optout@test.be', null);
        $this->assertEquals($frozen, $this->deliveryRepository->findByEmailId($first->id));
        $next = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($next->id, null);
        $this->service->startSending($next->id, null);
        $this->assertSame(['optout@test.be', 'ok@test.be'],
            array_column($this->deliveryRepository->findByEmailId($next->id), 'emailAddress'));
    }

    public function testStartSendingHonorsTheExternalSuppressionList(): void
    {
        $this->suppressedAddressRepository->suppress('Optout@Test.be');
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'optout@test.be', 'data' => ['Email' => 'optout@test.be']],
            ['member_id' => null, 'email' => 'ok@test.be', 'data' => ['Email' => 'ok@test.be']],
        ]);

        $email = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        // The unsubscribed address gets no message at all (§2.3: the
        // suppressed addresses are left out of a row); the other one does.
        $deliveries = $this->deliveryRepository->findByEmailId($email->id);
        $this->assertSame(['ok@test.be'], array_map(fn(Delivery $d) => $d->emailAddress, $deliveries));
        $this->assertSame(Delivery::STATUS_PENDING, $deliveries[0]->status);
    }

    /**
     * #244. `suppress()` caught every PDOException — the intent was « the
     * hash is already there », the reach was « anything at all ». A table
     * missing after a half-applied schema, a full or read-only database,
     * a dropped connection: the unsubscribe was lost in silence, and the
     * next campaign wrote to somebody who had asked not to be written to.
     */
    public function testAnUnsubscribeIsNeverLostInSilence(): void
    {
        // Twice is not an error: the mailbox prefetch, the confirmation
        // page and a manual resubmit all land here for one address.
        $this->suppressedAddressRepository->suppress('deux-fois@test.be');
        $this->suppressedAddressRepository->suppress('deux-fois@test.be');
        $this->assertTrue($this->suppressedAddressRepository->isSuppressed('deux-fois@test.be'));

        // Anything else is.
        $this->pdo->exec('DROP TABLE mass_mail_suppressed_addresses');
        $this->expectException(\PDOException::class);
        $this->suppressedAddressRepository->suppress('perdue@test.be');
    }

    public function testMergeMemberWithoutAnyAddressIsATargetWithoutMessageNotARefusal(): void
    {
        $memberId = $this->createMemberWithEmail(null);
        $audienceId = $this->createAudience([
            ['member_id' => $memberId, 'email' => null, 'data' => ['Tiers' => 'D1']],
        ]);

        $email = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        $this->assertSame(0, $this->service->getStatusCounts($email->id)['total']);
        $this->assertSame(1, $this->service->getTargetCount($email->id));
        $this->assertSame(1, $this->service->getTrackingData($email->id)['targets_without_message']);
        // Nothing to send: finished at once rather than « en cours » for good.
        $this->assertSame(Email::STATUS_SENT, $this->service->findById($email->id)?->status);
    }

    public function testGetMergePreviewRendersTheRowAndFlagsProblems(): void
    {
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'a@test.be', 'data' => ['Email' => 'a@test.be', 'Prenom' => 'Louis', 'Montant' => '145']],
            ['member_id' => null, 'email' => 'b@test.be', 'data' => ['Email' => 'b@test.be', 'Prenom' => 'Emma', 'Montant' => '']],
        ]);

        $email = $this->service->createDraft(
            'Infos {{Prenom}}', '<p>{{Prenom}} doit {{Montant}} € — {{Typo}}</p>', $this->sectionId,
            Email::LIST_TYPE_MAIL_MERGE, null, null, [], null, $this->unrestricted, $audienceId
        );

        $first = $this->service->getMergePreview($email->id, 0, 1, $this->unrestricted);
        $this->assertSame(0, $first['offset']);
        $this->assertSame(2, $first['total']);
        $this->assertSame('Infos Louis', $first['subject']);
        $this->assertStringContainsString('Louis doit 145', $first['body_html']);
        $this->assertSame('a@test.be', $first['recipient_label']);
        $this->assertSame(['Typo'], $first['unknown_tokens']);
        $this->assertSame([], $first['missing_values']);

        $second = $this->service->getMergePreview($email->id, 1, 1, $this->unrestricted);
        $this->assertSame(['Montant'], $second['missing_values']);

        // Out-of-range offsets clamp instead of erroring.
        $this->assertSame(1, $this->service->getMergePreview($email->id, 99, 1, $this->unrestricted)['offset']);
    }

    public function testSendTestEmailRendersThePreviewedMergeRow(): void
    {
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'a@test.be', 'data' => ['Email' => 'a@test.be', 'Prenom' => 'Louis', 'Montant' => '145']],
            ['member_id' => null, 'email' => 'b@test.be', 'data' => ['Email' => 'b@test.be', 'Prenom' => 'Emma', 'Montant' => '80']],
        ]);
        $email = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($email->id, null);

        // Rebuild the service around a capturing MailService mock — same
        // approach as testSendTestEmailUsesSectionSenderIdentity() below.
        $capturedTo = null;
        $capturedSubject = null;
        $capturedBody = null;
        $mailServiceMock = $this->createMock(MailService::class);
        $mailServiceMock->expects($this->once())->method('send')
            ->willReturnCallback(function (...$args) use (&$capturedTo, &$capturedSubject, &$capturedBody): void {
                $capturedTo = $args[0];
                $capturedSubject = $args[1];
                $capturedBody = $args[2];
            });
        // The shape getDefaultSender() really answers — see siteMailService().
        $mailServiceMock->method('getDefaultSender')
            ->willReturn(['address' => 'unite@test.be', 'name' => 'Test Unité']);
        $service = $this->buildServiceWithMailService($mailServiceMock);

        $service->sendTestEmail($email->id, 'chief@test.be', 1, 'chief@test.be', $this->unrestricted, 1);

        // **The address is the whole point of a test send, and it is not
        // the row's.** This renders Emma's row — `b@test.be` — and posts it
        // to the chief who asked for the preview. A regression that sent it
        // to the audience row's own address instead would mail a stranger's
        // merged data to that stranger, and every assertion below would
        // still have passed.
        $this->assertSame('chief@test.be', $capturedTo);
        $this->assertSame('[TEST] Infos pour Emma', $capturedSubject);
        $this->assertStringContainsString('Cher Emma, montant : 80', $capturedBody);
    }

    public function testTrackingShowsExternalRecipientsByTheirAddress(): void
    {
        $audienceId = $this->createAudience([
            ['member_id' => null, 'email' => 'ext@test.be', 'data' => ['Email' => 'ext@test.be']],
        ]);
        $email = $this->createMergeDraft($audienceId);
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        $tracking = $this->service->getTrackingData($email->id);
        $this->assertSame('ext@test.be', $tracking['messages'][0]['delivery']->emailAddress);
        $this->assertSame('', $tracking['messages'][0]['members'], 'a file address concerns no member');
        $this->assertSame(2, $tracking['messages'][0]['row_index']);
        $this->assertSame(0, $tracking['target_count']);
    }

    // --- Multi-year selection: merge + dedup by address (module addendum) ---

    public function testStartSendingMergesAndDedupesAcrossSelectedYears(): void
    {
        $previousYearId = $this->createPastScoutYear();

        // Same person (same address), active in both years — must count once.
        $bothYears = $this->createMemberWithEmail('both@test.be', scoutYearId: $this->scoutYearId);
        $this->createMemberWithEmail('both@test.be', scoutYearId: $previousYearId);
        // Only in the previous year.
        $this->createMemberWithEmail('onlyprevious@test.be', scoutYearId: $previousYearId);

        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId, $previousYearId], null, $this->unrestricted
        );
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        // 2 real people, not 3 rows — the "both@test.be" duplicate collapsed.
        $counts = $this->service->getStatusCounts($email->id);
        $this->assertSame(2, $counts['total']);
    }

    private function createPastScoutYear(int $yearsBack = -1): int
    {
        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear($yearsBack);
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 0)");
        return (int) $this->pdo->lastInsertId();
    }

    private function addMemberYear(int $memberId, int $scoutYearId, string $email): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                                       email_encrypted, email_blind_index, unit_mail_consent, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1, 1)'
        );
        $stmt->execute([
            $memberId,
            $scoutYearId,
            $encryption->encrypt('John', 'member_years.first_name'),
            $encryption->encrypt('Doe', 'member_years.last_name'),
            $encryption->encrypt($email, 'member_years.email'),
            $encryption->blindIndex($email, 'email'),
        ]);
    }

    /**
     * The « Anciens » list is the only one whose recipients do not share
     * one scout year: each former member is reached at the address of
     * THEIR OWN last active year, and the recipient row must carry that
     * year — the tracking page looks a profile up by it, and theirs only
     * exists for that year.
     */
    public function testStartSendingTagsEachFormerMemberWithTheirOwnLastActiveYear(): void
    {
        $lastYear = $this->createPastScoutYear(-1);
        $twoYearsAgo = $this->createPastScoutYear(-2);
        $threeYearsAgo = $this->createPastScoutYear(-3);

        $recent = $this->createMemberWithEmail('recent@test.be', scoutYearId: $twoYearsAgo);
        $this->addMemberYear($recent, $lastYear, 'recent@test.be');

        $older = $this->createMemberWithEmail('older@test.be', scoutYearId: $threeYearsAgo);
        $this->addMemberYear($older, $twoYearsAgo, 'older@test.be');

        // Still here: never a former member, whatever their history.
        $stillHere = $this->createMemberWithEmail('encore@test.be', scoutYearId: $twoYearsAgo);
        $this->addMemberYear($stillHere, $this->scoutYearId, 'encore@test.be');

        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_FORMER_MEMBERS, null, null,
            [$this->scoutYearId], null, $this->unrestricted
        );
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        $byMember = [];
        foreach ($this->targetRepository->findByEmailId($email->id) as $target) {
            $byMember[$target->memberId] = $target->scoutYearId;
        }

        $this->assertSame([$recent, $older], array_keys($byMember));
        $this->assertSame($lastYear, $byMember[$recent]);
        $this->assertSame($twoYearsAgo, $byMember[$older]);
    }

    // --- Sender/list authorization (plain section chief vs chef d'unité) ---

    public function testPlainChiefCanCreateDraftForOwnSectionAndChiefsList(): void
    {
        $auth = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);

        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_SECTION, null, $this->sectionId,
            [$this->scoutYearId], null, $auth
        );
        $this->assertSame($this->sectionId, $email->sectionId);

        $chiefsEmail = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
            [$this->scoutYearId], null, $auth
        );
        $this->assertSame(Email::LIST_TYPE_DEFAULT_CHIEFS, $chiefsEmail->listType);
    }

    public function testPlainChiefCannotTargetActiveMembersOrAnotherSection(): void
    {
        $auth = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);

        $this->expectException(MassMailException::class);
        $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId], null, $auth
        );
    }

    public function testPlainChiefCannotTargetAnotherSectionsDefaultList(): void
    {
        $auth = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);

        $this->expectException(MassMailException::class);
        $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_SECTION, null, $this->otherSectionId,
            [$this->scoutYearId], null, $auth
        );
    }

    public function testPlainChiefCannotSendFromAnotherSection(): void
    {
        $auth = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);

        $this->expectException(MassMailException::class);
        $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->otherSectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
            [$this->scoutYearId], null, $auth
        );
    }

    public function testChefDUniteCanTargetAnyListAndSection(): void
    {
        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->otherSectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId], null, $this->unrestricted
        );
        $this->assertSame(Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, $email->listType);
    }

    public function testUpdateDraftDoesNotReCheckAnUnchangedOutOfScopeList(): void
    {
        // A chef d'unité creates a draft targeting "Membres actifs" — out of
        // scope for a plain section chief.
        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId], null, $this->unrestricted
        );

        $restrictedAuth = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);
        // The plain chief only edits the subject — list/section untouched —
        // must succeed even though they could never have picked that list themselves.
        $updated = $this->service->updateDraft(
            $email->id, 'Nouveau sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId], $restrictedAuth
        );
        $this->assertSame('Nouveau sujet', $updated->subject);
    }

    /**
     * Issue #1262: the checks above only look at what the form CHANGED, so a
     * draft left in a section its editor no longer animates was rewritten
     * without a question. The section the draft is written for is checked
     * every time, changed or not.
     */
    public function testUpdateDraftRefusesAnEditorWhoNoLongerAnimatesTheSectionOfTheDraft(): void
    {
        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
            [$this->scoutYearId], null, $this->unrestricted
        );
        // Animates another section only, nothing of $this->sectionId.
        $formerAnimateur = new SenderAuthorization(false, [$this->otherSectionId], $this->otherSectionId);

        try {
            $this->service->updateDraft(
                $email->id, 'Réécrit', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
                [$this->scoutYearId], $formerAnimateur
            );
            $this->fail('A former animateur rewrote the draft of a section it left.');
        } catch (MassMailException $e) {
            $this->assertStringContainsString("n'animez plus la section", $e->getMessage());
        }
        $this->assertSame('Sujet', $this->service->findById($email->id)?->subject, 'written before the refusal');
    }

    /**
     * Issue #1262, the other end of the same rule: every action on a draft
     * follows the sections animated today, so a draft may only be CREATED for
     * one of them. The locked sender section comes from a display helper (the
     * main function of the highest-role member, or the first section) and
     * can name a section the account does not staff — it used to create a
     * draft its own author was then refused.
     */
    public function testCreateDraftRefusesASenderSectionTheAccountDoesNotAnimate(): void
    {
        $locksOnASectionItDoesNotStaff = new SenderAuthorization(false, [$this->otherSectionId], $this->sectionId);
        $before = $this->service->findFiltered('', null, null, 1)['total'];

        try {
            $this->service->createDraft(
                'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
                [$this->scoutYearId], null, $locksOnASectionItDoesNotStaff
            );
            $this->fail('A draft was created for a section the account does not animate.');
        } catch (MassMailException $e) {
            $this->assertStringContainsString("n'animez pas la section expéditrice", $e->getMessage());
        }
        $this->assertSame($before, $this->service->findFiltered('', null, null, 1)['total'], 'an orphan draft was written');
    }

    public function testUpdateDraftLetsTheCurrentAnimateurAndTheUnitChiefEditTheDraft(): void
    {
        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
            [$this->scoutYearId], null, $this->unrestricted
        );

        $current = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);
        $this->assertSame('Par l\'animateur', $this->service->updateDraft(
            $email->id, 'Par l\'animateur', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
            [$this->scoutYearId], $current
        )->subject);
        $this->assertSame('Par le chef d\'unité', $this->service->updateDraft(
            $email->id, 'Par le chef d\'unité', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
            [$this->scoutYearId], $this->unrestricted
        )->subject);
    }

    public function testUpdateDraftRejectsSwitchingToAnOutOfScopeList(): void
    {
        $restrictedAuth = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);
        // Starts on an allowed list ("Animateurs uniquement") ...
        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_CHIEFS, null, null,
            [$this->scoutYearId], null, $restrictedAuth
        );

        // ... then tries to switch to an out-of-scope one.
        $this->expectException(MassMailException::class);
        $this->service->updateDraft(
            $email->id, 'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId], $restrictedAuth
        );
    }

    // --- Scout year import gating ---

    public function testCannotCreateDraftForAFutureYearWithoutADeskImport(): void
    {
        $futureYearId = $this->createFutureScoutYear();

        $this->expectException(MassMailException::class);
        $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$futureYearId], null, $this->unrestricted
        );
    }

    public function testCanCreateDraftForAFutureYearOnceDeskHasBeenImported(): void
    {
        $futureYearId = $this->createFutureScoutYear();
        $this->pdo->exec("INSERT INTO import_journal (scout_year_id, line_count, member_count) VALUES ({$futureYearId}, 10, 5)");

        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$futureYearId], null, $this->unrestricted
        );
        $this->assertSame([$futureYearId], $email->scoutYearIds);
    }

    /** Issue #2035: a draft carrying a year no longer offered is corrected before it is saved again. */
    public function testUpdateDraftRefusesAnUnchangedYearNoLongerOffered(): void
    {
        $futureYearId = $this->createFutureScoutYear();
        $this->pdo->exec("INSERT INTO import_journal (scout_year_id, line_count, member_count) VALUES ({$futureYearId}, 10, 5)");
        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$futureYearId], null, $this->unrestricted
        );
        $this->pdo->exec("DELETE FROM import_journal WHERE scout_year_id = {$futureYearId}");

        $this->expectException(MassMailException::class);
        $this->expectExceptionMessage('années scoutes proposées');
        $this->service->updateDraft(
            $email->id, 'Nouveau sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS,
            null, null, [$futureYearId], $this->unrestricted
        );
    }

    /** Issue #2035: a year older than the previous one, posted by a section's animateur. */
    public function testAYearOlderThanThePreviousOneIsRefusedAtEveryStep(): void
    {
        $oldYearId = $this->createPastScoutYear(-3);
        $animateur = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);
        $create = fn(array $years) => $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_SECTION, null, $this->sectionId,
            $years, null, $animateur
        );
        $assertRefused = function (callable $attempt): void {
            try {
                $attempt();
                $this->fail('The year should have been refused.');
            } catch (MassMailException $e) {
                $this->assertStringContainsString('années scoutes proposées', $e->getMessage());
            }
        };

        $assertRefused(fn() => $create([$oldYearId]));
        $assertRefused(fn() => $create([$this->scoutYearId, $oldYearId]));

        $email = $create([$this->scoutYearId]);
        $assertRefused(fn() => $this->service->updateDraft(
            $email->id, 'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_SECTION, null,
            $this->sectionId, [$oldYearId], $animateur
        ));

        // A draft written before the rule, or left over from a past year.
        $this->pdo->prepare('UPDATE mass_mail_email_scout_years SET scout_year_id = ? WHERE email_id = ?')
            ->execute([$oldYearId, $email->id]);
        $this->service->moveToTest($email->id, null);
        $assertRefused(fn() => $this->service->startSending($email->id, null));
        $this->assertSame(Email::STATUS_TEST, $this->service->findById($email->id)?->status);
    }

    /** Issue #2035: « Anciens » hides the choice of years, so a stored one never blocks the email. */
    public function testAListThatIgnoresTheYearsIsNotRefusedForAStoredOne(): void
    {
        $oldYearId = $this->createPastScoutYear(-3);

        $email = $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_FORMER_MEMBERS, null, null,
            [$oldYearId], null, $this->unrestricted
        );

        $this->assertSame([$oldYearId], $email->scoutYearIds);

        // Saved again from the page: the hidden choice submits nothing for a
        // year it does not render.
        $saved = $this->service->updateDraft(
            $email->id, 'Sujet corrigé', '<p>Corps</p>', $this->sectionId,
            Email::LIST_TYPE_DEFAULT_FORMER_MEMBERS, null, null, [], $this->unrestricted
        );
        $this->assertSame('Sujet corrigé', $saved->subject);
    }

    /** Issue #2035: ignoring the years is not accepting an id that names none. */
    public function testAListThatIgnoresTheYearsStillRefusesAYearThatDoesNotExist(): void
    {
        $this->expectException(MassMailException::class);
        $this->expectExceptionMessage('Année scoute inconnue.');

        $this->service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_FORMER_MEMBERS, null, null,
            [99999], null, $this->unrestricted
        );
    }

    /** Issue #2035: the rows of somebody else's file are not read through the preview or a test send. */
    public function testMergePreviewAndTestSendAreRefusedToAnotherAccount(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new \Core\Security\UserAccountRepository($this->pdo, $encryption);
        $ownerId = $accounts->create('owner@test.be')->id;
        $otherId = $accounts->create('other@test.be')->id;
        $audienceId = $this->createAudience(
            [['member_id' => null, 'email' => 'a@test.be', 'data' => ['Email' => 'a@test.be', 'Prenom' => 'A', 'Montant' => '10']]],
            $ownerId
        );
        $animateur = new SenderAuthorization(false, [$this->sectionId], $this->sectionId);
        $email = $this->createMergeDraft($audienceId, $animateur, $ownerId);
        $this->service->moveToTest($email->id, null);

        $this->assertSame(0, $this->service->getMergePreview($email->id, 0, $ownerId, $animateur)['offset']);
        foreach ([
            fn() => $this->service->getMergePreview($email->id, 0, $otherId, $animateur),
            fn() => $this->service->sendTestEmail($email->id, 'other@test.be', $otherId, 'other@test.be', $animateur),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Another account should not read the file.');
            } catch (MassMailException $e) {
                $this->assertStringContainsString("importée par quelqu'un d'autre", $e->getMessage());
            }
        }
    }

    private function createFutureScoutYear(): int
    {
        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear(1);
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 0)");
        return (int) $this->pdo->lastInsertId();
    }

    // --- Sender identity (module addendum: From = sender section, never the site's global mail config) ---

    public function testResolveSenderIdentityReturnsTheSectionsOwnEmailAndName(): void
    {
        $stmt = $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?');
        $stmt->execute(['meute-a@test.be', $this->sectionId]);

        $identity = $this->service->resolveSenderIdentity($this->sectionId);

        $this->assertSame('meute-a@test.be', $identity['address']);
        $this->assertSame('Meute A', $identity['name']);
    }

    public function testResolveSenderIdentityFallsBackToNullAddressWhenSectionHasNoEmail(): void
    {
        // $this->sectionId was created with no email (see setUp).
        $identity = $this->service->resolveSenderIdentity($this->sectionId);

        $this->assertNull($identity['address']);
        $this->assertSame('Meute A', $identity['name']);
    }

    /**
     * `resolveSenderIdentity()`'s null is an INSTRUCTION to send() («
     * use the site's own configuration »), and a screen cannot print an
     * instruction. The test-mode preview names the sender the recipient
     * will actually read, which means resolving that fallback — once,
     * here, rather than in a template guessing at it.
     */
    public function testTheDisplayedSenderFallsBackToTheSiteConfigurationRatherThanToNothing(): void
    {
        // $this->sectionId has no email of its own (see setUp).
        $displayed = $this->service->resolveDisplayedSender($this->sectionId);

        $this->assertSame('unite@test.be', $displayed['address']);
        // The NAME is still the section's: send() takes it as an
        // override, and a non-null override wins whatever the address did.
        $this->assertSame('Meute A', $displayed['name']);
    }

    public function testTheDisplayedSenderIsTheSectionsOwnAddressWhenItHasOne(): void
    {
        $stmt = $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?');
        $stmt->execute(['meute-a@test.be', $this->sectionId]);

        $this->assertSame(
            ['address' => 'meute-a@test.be', 'name' => 'Meute A'],
            $this->service->resolveDisplayedSender($this->sectionId)
        );
    }

    // ── Une adresse que le site ne peut pas aligner (issue #418) ───────

    /**
     * **The case that used to be sent anyway, and refused at the far end.**
     * The site signs for `test.be`; a section on `telenet.be` aligns with
     * neither SPF nor DKIM, so the message fails DMARC and Telenet's own
     * `p=reject` throws it away — while every screen here stays green.
     *
     * So the `From:` becomes the site's (a null override), the section is
     * named in the display name, and the section's address moves to
     * `Reply-To:` where « Répondre » still finds it.
     */
    public function testASectionAddressTheSiteCannotSignForIsMovedToReplyTo(): void
    {
        $stmt = $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?');
        $stmt->execute(['meute-a@telenet.be', $this->sectionId]);

        $identity = $this->service->resolveSenderIdentity($this->sectionId);

        $this->assertNull($identity['address'], 'the From: has to be an address the site can sign for');
        $this->assertSame('Meute A (Test Unité)', $identity['name']);
        $this->assertSame('meute-a@telenet.be', $identity['reply_to']);
        $this->assertSame('meute-a@telenet.be', $identity['contact']);
    }

    /** A subdomain of the site's own domain is signed for, so it is kept. */
    public function testASectionOnASubdomainKeepsItsOwnFrom(): void
    {
        $stmt = $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?');
        $stmt->execute(['meute-a@meutes.test.be', $this->sectionId]);

        $identity = $this->service->resolveSenderIdentity($this->sectionId);

        $this->assertSame('meute-a@meutes.test.be', $identity['address']);
        $this->assertSame('Meute A', $identity['name']);
        $this->assertNull($identity['reply_to'], 'the From: is the section already');
    }

    /**
     * A look-alike domain is not a subdomain, and this is the assertion
     * that says the rule is not a substring search: `test.be.evil.com`
     * contains the site's whole domain and belongs to somebody else.
     */
    public function testALookAlikeDomainIsNotTreatedAsTheSites(): void
    {
        $stmt = $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?');
        $stmt->execute(['meute-a@test.be.evil.com', $this->sectionId]);

        $identity = $this->service->resolveSenderIdentity($this->sectionId);

        $this->assertNull($identity['address']);
        $this->assertSame('meute-a@test.be.evil.com', $identity['reply_to']);
    }

    /**
     * **The screen shows what will really leave** — its whole contract.
     * A preview naming the section's address for a message that will go out
     * under the site's would be the one screen the author checks telling
     * them the opposite of what happens.
     */
    public function testTheDisplayedSenderShowsTheSubstitutionRatherThanTheSectionAddress(): void
    {
        $stmt = $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?');
        $stmt->execute(['meute-a@telenet.be', $this->sectionId]);

        $this->assertSame(
            ['address' => 'unite@test.be', 'name' => 'Meute A (Test Unité)'],
            $this->service->resolveDisplayedSender($this->sectionId)
        );
    }

    /**
     * `contact` is the address a human reaches this mailing at, and it is
     * never null — which is what the seed copy's `mailto:` unsubscribe
     * header needs. With `address` it wrote `<mailto:?subject=unsubscribe>`
     * for every section without an e-mail, and a malformed header is
     * precisely the bulk-sender signal that copy exists to measure.
     */
    public function testTheContactAddressFallsBackToTheSiteAndIsNeverEmpty(): void
    {
        // $this->sectionId has no e-mail of its own (see setUp).
        $identity = $this->service->resolveSenderIdentity($this->sectionId);

        $this->assertSame('unite@test.be', $identity['contact']);
        $this->assertNull($identity['address']);
        $this->assertNull($identity['reply_to']);
    }

    // ── The preview opens on somebody at random ─────────────────────────

    /**
     * Line 1 is the row whose values the author already had in front of
     * them while writing, so it is the one row their variables were
     * unconsciously fitted to — the one row a preview proves nothing
     * about. Asked with no offset, the preview picks somebody.
     *
     * Twenty draws over ten rows: the odds of them all landing on the
     * same row are 10 × (1/10)^20, which is not a flaky test.
     */
    public function testThePreviewOpensOnARowChosenAtRandom(): void
    {
        $rows = [];
        for ($i = 1; $i <= 10; $i++) {
            $rows[] = ['member_id' => null, 'email' => "ligne{$i}@test.be",
                'data' => ['Email' => "ligne{$i}@test.be", 'Prenom' => 'Nom' . $i]];
        }
        $email = $this->createMergeDraft($this->createAudience($rows));

        $seen = [];
        for ($i = 0; $i < 20; $i++) {
            $preview = $this->service->getMergePreview($email->id, null, 1, $this->unrestricted);
            $this->assertGreaterThanOrEqual(0, $preview['offset']);
            $this->assertLessThan(10, $preview['offset']);
            $seen[$preview['offset']] = true;
        }

        $this->assertGreaterThan(1, count($seen), 'A preview that always opens on the same row is not a sample.');
    }

    /**
     * The other half: the arrows still walk the file in order. Random is
     * where the reader LANDS, never where they are kept.
     */
    public function testAnExplicitOffsetIsStillTheRowThatIsShown(): void
    {
        $email = $this->createMergeDraft($this->createAudience([
            ['member_id' => null, 'email' => 'a@test.be', 'data' => ['Email' => 'a@test.be', 'Prenom' => 'Anne']],
            ['member_id' => null, 'email' => 'b@test.be', 'data' => ['Email' => 'b@test.be', 'Prenom' => 'Bruno']],
        ]));

        $this->assertSame(1, $this->service->getMergePreview($email->id, 1, 1, $this->unrestricted)['offset']);
        $this->assertSame(0, $this->service->getMergePreview($email->id, 0, 1, $this->unrestricted)['offset']);
        // Out of range is clamped, as it always was.
        $this->assertSame(1, $this->service->getMergePreview($email->id, 99, 1, $this->unrestricted)['offset']);
    }

    public function testSendTestEmailUsesTheSenderSectionsAddressNotTheSiteDefault(): void
    {
        $stmt = $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?');
        $stmt->execute(['meute-a@test.be', $this->sectionId]);

        $mailServiceMock = $this->createMock(MailService::class);
        // **`getDefaultSender()` has to answer the shape it really
        // answers.** Left unconfigured, the mock returns `[]`, which the
        // comment on `siteMailService()` above already flags as a shape this
        // method never returns — and since issue #418 the service reads the
        // site's own address from it to decide whether it can sign for the
        // section's. An empty array there is a test double disagreeing with
        // production, not a case worth supporting.
        $mailServiceMock->method('getDefaultSender')
            ->willReturn(['address' => 'unite@test.be', 'name' => 'Test Unité']);
        $mailServiceMock->expects($this->once())->method('send')->with(
            'to@test.be',
            $this->anything(),
            $this->anything(),
            $this->anything(),
            // **`null`, asserted rather than waved through.** This argument
            // used to be `$this->anything()`, which reads an argument and
            // pins nothing — and that is what let the test send keep a
            // hardcoded null after `resolveSenderIdentity()` started
            // answering a `reply_to` (found in review on #573). Here the
            // section's address IS the `From:`, so a `Reply-To:` repeating it
            // would be one more header to keep in step for no reader.
            null,
            $this->anything(),
            'meute-a@test.be',
            'Meute A'
        );

        $service = $this->buildServiceWithMailService($mailServiceMock);

        $email = $service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId], null, $this->unrestricted
        );
        $service->moveToTest($email->id, null);

        $service->sendTestEmail($email->id, 'to@test.be', 1, 'to@test.be', $this->unrestricted);
    }

    /** Issue #2189: the test message's text part is converted like the batch's. */
    public function testTheTestSendTextPartKeepsParagraphsAndLinks(): void
    {
        $to = '';
        $text = '';
        $mailer = $this->createMock(MailService::class);
        $mailer->method('getDefaultSender')->willReturn(['address' => 'unite@test.be', 'name' => 'Unité']);
        $mailer->expects($this->once())->method('send')
            ->willReturnCallback(static function (...$args) use (&$to, &$text): void {
                $to = $args[0];
                $text = $args[3];
            });
        $service = $this->buildServiceWithMailService($mailer);
        $email = $service->createDraft(
            'Sujet',
            '<p>Bonjour à tous,</p><p><a href="https://example.org/w?a=1&amp;b=2">Infos</a></p>',
            $this->sectionId,
            Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS,
            null,
            null,
            [$this->scoutYearId],
            null,
            $this->unrestricted
        );
        $service->moveToTest($email->id, null);

        $service->sendTestEmail($email->id, 'to@test.be', 1, 'to@test.be', $this->unrestricted);

        $this->assertSame('to@test.be', $to);
        $this->assertSame("Bonjour à tous,\n\nInfos : https://example.org/w?a=1&b=2", $text);
    }

    /**
     * **The test send has to show what the batch sends, for the sections this
     * rule is about too** (found in review on #573).
     *
     * `sendTestEmail()` passed a hardcoded null where `SendBatchHandler`
     * passes `$sender['reply_to']`. For a section whose address this site
     * cannot sign for, the substituted `From:` names the section while
     * `MailService::send()`'s own fallback routed « Répondre » to the SITE —
     * so the one message a chief reads before sending to everybody described
     * a behaviour the real send does not have.
     */
    public function testTheTestSendCarriesTheSameReplyToAsTheBatchForAMisalignedSection(): void
    {
        $stmt = $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?');
        $stmt->execute(['meute-a@telenet.be', $this->sectionId]);

        $mailServiceMock = $this->createMock(MailService::class);
        $mailServiceMock->method('getDefaultSender')
            ->willReturn(['address' => 'unite@test.be', 'name' => 'Test Unité']);
        $mailServiceMock->expects($this->once())->method('send')->with(
            'to@test.be',
            $this->anything(),
            $this->anything(),
            $this->anything(),
            // Where the reply goes: the section, as on the real batch.
            'meute-a@telenet.be',
            $this->anything(),
            // No `From:` override — the site's own address, the one it signs
            // for — under the substituted name.
            null,
            'Meute A (Test Unité)'
        );

        $service = $this->buildServiceWithMailService($mailServiceMock);

        $email = $service->createDraft(
            'Sujet', '<p>Corps</p>', $this->sectionId, Email::LIST_TYPE_DEFAULT_ACTIVE_MEMBERS, null, null,
            [$this->scoutYearId], null, $this->unrestricted
        );
        $service->moveToTest($email->id, null);

        $service->sendTestEmail($email->id, 'to@test.be', 1, 'to@test.be', $this->unrestricted);
    }

    // ── Deleting an email before its sending starts (issue #755) ────────

    public function testADraftIsDeletedWithItsYearsAndJournalledWithoutContent(): void
    {
        $email = $this->createDraft();

        $this->service->deleteUnsent($email->id, 7);

        $this->assertNull($this->service->findById($email->id));
        $this->assertSame(0, $this->countWhere('mass_mail_email_scout_years', $email->id));
        $entries = $this->journalEntries('email_deleted');
        $this->assertCount(1, $entries);
        $this->assertStringNotContainsString('Sujet', (string) $entries[0]['description'] . (string) $entries[0]['context']);
    }

    public function testAnEmailInTestIsDeletedToo(): void
    {
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);

        $this->service->deleteUnsent($email->id, null);

        $this->assertNull($this->service->findById($email->id));
    }

    public function testASendingOrSentEmailIsNeverDeleted(): void
    {
        $this->createMemberWithEmail('valid@test.be');
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $this->service->startSending($email->id, null);

        foreach ([Email::STATUS_SENDING, Email::STATUS_SENT] as $status) {
            $this->pdo->prepare('UPDATE mass_mail_emails SET status = ? WHERE id = ?')->execute([$status, $email->id]);
            try {
                $this->service->deleteUnsent($email->id, null);
                $this->fail("a {$status} email was deleted");
            } catch (MassMailException $e) {
                $this->assertSame(
                    "Cet e-mail est déjà en cours d'envoi ou a été envoyé et ne peut plus être supprimé.",
                    $e->getMessage()
                );
            }
            $this->assertNotNull($this->service->findById($email->id));
            $this->assertSame(1, $this->countWhere('mass_mail_deliveries', $email->id), 'its tracking stays');
        }
    }

    /**
     * The DELETE asks the status itself: a start that won the race since
     * the email was read leaves it whole.
     */
    public function testTheDeletionIsConditionalOnTheStatusAtTheMomentItRuns(): void
    {
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $repository = new EmailRepository($this->pdo);

        $this->assertTrue($repository->transitionStatus($email->id, Email::STATUS_TEST, Email::STATUS_SENDING));
        $this->assertFalse($repository->deleteIfNotStarted($email->id), 'started first: the deletion loses');
        $this->assertNotNull($this->service->findById($email->id));
    }

    /** And the other way round: a deleted email cannot be started. */
    public function testADeletedEmailCannotBeStarted(): void
    {
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        $repository = new EmailRepository($this->pdo);

        $this->assertTrue($repository->deleteIfNotStarted($email->id));
        $this->assertFalse($repository->transitionStatus($email->id, Email::STATUS_TEST, Email::STATUS_SENDING));
    }

    /** A deletion refused part-way removes nothing: the draft and its year are both still there. */
    public function testADeletionRefusedPartWayLeavesTheDraftWhole(): void
    {
        $email = $this->createDraft();
        $this->assertSame(1, $this->countWhere('mass_mail_email_scout_years', $email->id));
        $this->pdo->exec(
            'CREATE TRIGGER refuse_attachment_delete BEFORE DELETE ON mass_mail_attachments '
            . "BEGIN SELECT RAISE(ABORT, 'attachment delete refused'); END"
        );
        $this->pdo->prepare('INSERT INTO mass_mail_attachments (email_id, file_id) VALUES (?, ?)')
            ->execute([$email->id, 1]);

        try {
            (new EmailRepository($this->pdo))->deleteIfNotStarted($email->id);
            $this->fail('The refused delete must reach the caller.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('attachment delete refused', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertNotNull($this->service->findById($email->id));
        $this->assertSame(1, $this->countWhere('mass_mail_email_scout_years', $email->id));
    }

    /** A start whose freeze fails leaves the email in test, nothing frozen. */
    public function testAFailedFreezeLeavesTheEmailInTest(): void
    {
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);
        // A list type nothing can resolve: the freeze throws.
        $this->pdo->prepare('UPDATE mass_mail_emails SET list_type = ? WHERE id = ?')->execute(['custom', $email->id]);

        try {
            $this->service->startSending($email->id, null);
        } catch (\Throwable) {
        }

        $this->assertSame(Email::STATUS_TEST, $this->service->findById($email->id)?->status);
        $this->assertSame(0, $this->countWhere('mass_mail_deliveries', $email->id));
        $this->assertSame(0, $this->countWhere('mass_mail_targets', $email->id));
    }

    public function testDeletingRemovesTheAttachmentsAndTheirFilesButNotAFileAnotherEmailStillUses(): void
    {
        $email = $this->createDraft();
        $other = $this->createDraft();
        $own = $this->storedFile('propre');
        $shared = $this->storedFile('partage');
        $this->service->addAttachment($email->id, $own['id']);
        $this->service->addAttachment($email->id, $shared['id']);
        $this->service->addAttachment($other->id, $shared['id']);

        $this->service->deleteUnsent($email->id, null);

        $this->assertSame(0, $this->countWhere('mass_mail_attachments', $email->id));
        $this->assertFalse(is_file($own['path']), 'its own file is gone');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files WHERE id = ' . $own['id'])->fetchColumn());
        $this->assertTrue(is_file($shared['path']), 'the other email still sends it');
        $this->assertSame(1, $this->countWhere('mass_mail_attachments', $other->id));
        @unlink($shared['path']);
    }

    /** A mail-merge audience is shared and has its own retention: it stays. */
    public function testDeletingAMergeDraftLeavesItsAudienceToItsOwnRetention(): void
    {
        $audienceId = $this->createAudience([['member_id' => null, 'email' => 'a@example.org', 'data' => ['Prénom' => 'Ana']]]);
        $email = $this->createMergeDraft($audienceId);

        $this->service->deleteUnsent($email->id, null);

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_audiences WHERE id = ' . $audienceId)->fetchColumn());
    }

    private function countWhere(string $table, int $emailId): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE email_id = ?");
        $stmt->execute([$emailId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{id: int, path: string}
     */
    private function storedFile(string $name): array
    {
        $relative = 'mass-mail-test-' . bin2hex(random_bytes(4)) . '-' . $name . '.pdf';
        $path = sys_get_temp_dir() . '/' . $relative;
        file_put_contents($path, '%PDF-1.4');
        $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, ?, 'application/pdf', 8, 'chief')"
        )->execute([$relative, $name . '.pdf']);

        return ['id' => (int) $this->pdo->lastInsertId(), 'path' => $path];
    }

    // ── Whom a test send may go to (issue #1934) ────────────────────────

    public function testATestSendGoesToAMemberAndIsJournaledWithoutTheAddress(): void
    {
        $memberId = $this->createMemberWithEmail('parent@test.be');
        [$service, $sentTo, $email] = $this->testSendSetup();

        $service->sendTestEmail($email->id, 'Parent@test.be', 7, 'chief@test.be', $this->unrestricted);

        $this->assertSame(['Parent@test.be'], $sentTo->getArrayCopy());
        $row = $this->pdo->query(
            "SELECT context, user_account_id FROM event_log WHERE event_type = 'email_test_sent'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame(7, (int) $row['user_account_id']);
        $this->assertSame(
            ['email_id' => $email->id, 'member_id' => $memberId, 'own_address' => false],
            json_decode((string) $row['context'], true)
        );
        $this->assertStringNotContainsStringIgnoringCase('parent@', (string) $row['context']);
    }

    /** One sentence for every refusal: it does not say which of them it was. */
    public function testATestSendIsRefusedToAStrangerAndToAnAddressNoMailingReaches(): void
    {
        $this->createMemberWithEmail('desinscrit@test.be');
        $this->suppressedAddressRepository->suppress('desinscrit@test.be');
        $replaced = $this->createMemberWithEmail('ancienne@test.be', scoutYearId: $this->createPastScoutYear());
        $this->addMemberYear($replaced, $this->scoutYearId, 'nouvelle@test.be');
        [$service, $sentTo, $email] = $this->testSendSetup();

        $messages = [];
        foreach (['victime@exemple.org', 'desinscrit@test.be', 'ancienne@test.be'] as $address) {
            try {
                $service->sendTestEmail($email->id, $address, 7, 'chief@test.be', $this->unrestricted);
                $this->fail($address . ' must be refused');
            } catch (MassMailException $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertCount(1, array_unique($messages));
        $this->assertSame([], $sentTo->getArrayCopy());
    }

    /** Refused addresses count: otherwise the answer could be asked of a whole list. */
    public function testTestSendsAreLimitedByTheHourRefusalsIncluded(): void
    {
        [$service, $sentTo, $email] = $this->testSendSetup();
        for ($i = 1; $i < MassMailService::TEST_SENDS_PER_HOUR; $i++) {
            try {
                $service->sendTestEmail($email->id, "inconnu{$i}@exemple.org", 7, 'chief@test.be', $this->unrestricted);
            } catch (MassMailException) {
                // Refused, and counted.
            }
        }
        $service->sendTestEmail($email->id, 'chief@test.be', 7, 'chief@test.be', $this->unrestricted);

        try {
            $service->sendTestEmail($email->id, 'chief@test.be', 7, 'chief@test.be', $this->unrestricted);
            $this->fail('one more than the hourly limit');
        } catch (MassMailException $e) {
            $this->assertStringContainsString('20 envois de test par heure', $e->getMessage());
        }
        $service->sendTestEmail($email->id, 'autre@test.be', 8, 'autre@test.be', $this->unrestricted);

        $this->assertSame(['chief@test.be', 'autre@test.be'], $sentTo->getArrayCopy());
    }

    /**
     * @return array{MassMailService, \ArrayObject<int, string>, Email}
     */
    private function testSendSetup(): array
    {
        /** @var \ArrayObject<int, string> $sentTo */
        $sentTo = new \ArrayObject();
        $mailer = $this->createStub(MailService::class);
        $mailer->method('getDefaultSender')->willReturn(['address' => 'unite@test.be', 'name' => 'Test Unité']);
        $mailer->method('send')->willReturnCallback(static function (...$args) use ($sentTo): void {
            $sentTo->append((string) $args[0]);
        });
        $email = $this->createDraft();
        $this->service->moveToTest($email->id, null);

        return [$this->buildServiceWithMailService($mailer), $sentTo, $email];
    }
}
