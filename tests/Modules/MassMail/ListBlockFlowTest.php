<?php

declare(strict_types=1);

namespace Tests\Modules\MassMail;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Http\Request;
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
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Modules\MassMail\Controller\UnsubscribeController;
use Modules\MassMail\Repository\AudienceRepository;
use Modules\MassMail\Repository\Email;
use Modules\MassMail\Repository\EmailAttachmentRepository;
use Modules\MassMail\Repository\EmailRepository;
use Modules\MassMail\Repository\ContactRepository;
use Modules\MassMail\Repository\ListBlockRepository;
use Modules\MassMail\Repository\MailingListRepository;
use Modules\MassMail\Repository\MemberResolutionRepository;
use Modules\MassMail\Repository\Delivery;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\TargetRepository;
use Modules\MassMail\Repository\SuppressedAddressRepository;
use Modules\MassMail\Service\ContactGroupImportService;
use Modules\MassMail\Service\ListBlockService;
use Modules\MassMail\Service\MailingListService;
use Modules\MassMail\Service\MassMailService;
use Modules\MassMail\Service\MergeRenderer;
use Modules\MassMail\Service\SenderAuthorization;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * A custom list is the UNION of its blocks — member groups resolved for
 * the email's years, contact groups always — end to end, from resolution
 * through the recipient freeze to the unsubscribe link at the foot of the
 * mail, and the numbers the list's page and « Voir les destinataires »
 * are built on.
 *
 * The things this file exists to pin are the ones that are easy to get
 * wrong and invisible when they are: an address brought by two blocks, or
 * by a contact and a member, is ONE recipient; an unsubscribed contact is
 * not written to; an unsubscribe reaches every group of every list; and
 * the years chosen on the email change the members and never the
 * contacts.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ListBlockFlowTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private MassMailService $massMailService;
    private MailingListService $listService;
    private ListBlockService $blockService;
    private ContactGroupImportService $contactGroups;
    private ContactRepository $contactRepository;
    private DeliveryRepository $deliveryRepository;
    private TargetRepository $targetRepository;
    private SuppressedAddressRepository $suppressedRepository;
    private \Core\Mail\Feedback\Bounce\BounceStateRepository $bounceStates;
    private MemberEmailService $memberEmailService;
    private int $scoutYearId;
    private int $sectionId;
    private AudienceRepository $audienceRepository;
    private int $functionId;
    private int $listId;
    private int $memberGroupId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        MassMailTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
);
        $memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository($connection, $this->encryption)
);

        $this->contactRepository = new ContactRepository($this->pdo, $this->encryption);
        $blockRepository = new ListBlockRepository($this->pdo);
        $listRepository = new MailingListRepository($this->pdo);
        $this->blockService = new ListBlockService(
            $blockRepository,
            $this->contactRepository,
            $listRepository,
            $this->createStub(JournalService::class)
        );
        $this->contactGroups = new ContactGroupImportService(
            $blockRepository,
            $this->contactRepository,
            $this->blockService,
            new SettingService(new SettingRepository($this->pdo)),
            $this->createStub(JournalService::class),
            new SuppressedAddressRepository($this->pdo)
        );
        $this->memberEmailService = $this->buildMemberEmailService($sectionService, $memberService);
        $this->suppressedRepository = new SuppressedAddressRepository($this->pdo);
        $this->listService = new MailingListService(
            $listRepository,
            new MemberResolutionRepository($this->pdo, $this->encryption),
            $sectionService,
            new FunctionRepository($this->pdo),
            null,
            $blockRepository,
            $this->contactRepository,
            null,
            null,
            null,
            null,
            null,
            $memberService,
            $this->memberEmailService,
            $this->suppressedRepository
        );

        $this->deliveryRepository = new DeliveryRepository($this->pdo, $this->encryption);
        $this->targetRepository = new TargetRepository($this->pdo);
        $this->massMailService = new MassMailService(
            new EmailRepository($this->pdo),
            $this->deliveryRepository,
            $this->targetRepository,
            new EmailAttachmentRepository($this->pdo),
            new FileRepository($this->pdo),
            $this->listService,
            $memberService,
            $this->memberEmailService,
            $sectionService,
            $this->createStub(MailService::class),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new HtmlSanitizer(),
            new ScoutYearService($this->pdo),
            new ImportJournalRepository($this->pdo),
            sys_get_temp_dir(),
            $this->audienceRepository = new AudienceRepository($this->pdo, $this->encryption),
            new MemberResolutionRepository($this->pdo, $this->encryption),
            $this->suppressedRepository,
            new MergeRenderer(),
            // A REAL bounce service over the same database. Null would
            // answer « jamais rebondi » to every question and the block
            // branch below could never be reached.
            new \Core\Mail\Feedback\Bounce\BounceService(
                $this->bounceStates = new \Core\Mail\Feedback\Bounce\BounceStateRepository(
                    $this->pdo,
                    $this->encryption
                )
            )
        );

        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current)
             VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 1)"
        );
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', {$branchId}, 'Meute')");
        $this->sectionId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO functions (desk_code, label, role) VALUES ('CHEF', 'Chef', 'chief')");
        $this->functionId = (int) $this->pdo->lastInsertId();

        $this->listId = $this->listService->createCustomList(
            'Les chefs et la commune',
            'Les chefs de la meute, plus la commune.',
            null
        )->id;
        $this->memberGroupId = $this->blockService->createMemberGroup(
            $this->listId,
            [$this->functionId],
            [$this->sectionId],
            [],
            null
        )->id;
    }

    public function testAListWithoutAnyBlockResolvesToNobody(): void
    {
        $this->createMember('chef@test.be');
        $emptyId = $this->listService->createCustomList('Vide', 'Aucun bloc.', null)->id;

        $this->assertSame(
            [],
            $this->listService->resolveMembersForYears('custom', $emptyId, null, [$this->scoutYearId])
        );
        $this->assertSame(0, $this->listService->summariseList($emptyId, $this->scoutYearId)['total']);
        $this->assertSame(['rows' => [], 'targets' => 0], $this->listService->listRecipients($emptyId, $this->scoutYearId));
    }

    /** And the send treats it as a list that resolves to zero recipients today. */
    public function testSendingToAListWithoutAnyBlockFreezesNobody(): void
    {
        $this->createMember('chef@test.be');
        $this->listId = $this->listService->createCustomList('Vide', 'Aucun bloc.', null)->id;

        $email = $this->sendableEmail();
        $sent = $this->massMailService->startSending($email->id, null);

        $this->assertSame([], $this->deliveryRepository->findByEmailId($email->id));
        // No batch will ever touch it: it is finished, not left sending.
        $this->assertSame(Email::STATUS_SENT, $sent->status);
    }

    public function testAListWithContactsOnlyResolvesToThoseContacts(): void
    {
        $listId = $this->listService->createCustomList('Carnet', 'Uniquement des contacts extérieurs.', null)->id;
        $this->contactGroup($listId, 'Commune', ['jeunesse@wavre.be']);

        $resolved = $this->listService->resolveMembersForYears('custom', $listId, null, [$this->scoutYearId]);

        $this->assertSame(
            [['member_id' => null, 'email' => 'jeunesse@wavre.be', 'scout_year_id' => null]],
            $resolved
        );
    }

    /**
     * « Les animateurs OU le trésorier » — the case a single set of
     * criteria could not express: two member groups are added, not
     * crossed.
     */
    public function testTwoMemberGroupsResolveToTheirUnion(): void
    {
        $this->createMember('chef@test.be');
        $this->pdo->exec("INSERT INTO functions (desk_code, label, role) VALUES ('TRES', 'Trésorier', 'identified')");
        $treasurerFunction = (int) $this->pdo->lastInsertId();
        $this->createMember('tresorier@test.be', $treasurerFunction);
        $this->blockService->createMemberGroup($this->listId, [$treasurerFunction], [], [], null);

        $resolved = $this->listService->resolveMembersForYears('custom', $this->listId, null, [$this->scoutYearId]);

        $this->assertEqualsCanonicalizing(['chef@test.be', 'tresorier@test.be'], array_column($resolved, 'email'));
    }

    public function testAMemberBroughtByTwoMemberGroupsIsOneRecipient(): void
    {
        $this->createMember('chef@test.be');
        $this->blockService->createMemberGroup($this->listId, [$this->functionId], [], [], null);

        $resolved = $this->listService->resolveMembersForYears('custom', $this->listId, null, [$this->scoutYearId]);

        $this->assertSame(['chef@test.be'], array_column($resolved, 'email'));
    }

    public function testAMemberGroupAndAContactGroupResolveToTheUnion(): void
    {
        $this->createMember('chef@test.be');
        $this->contactGroup($this->listId, 'Commune', ['jeunesse@wavre.be']);

        $resolved = $this->listService->resolveMembersForYears('custom', $this->listId, null, [$this->scoutYearId]);

        $this->assertEqualsCanonicalizing(
            ['chef@test.be', 'jeunesse@wavre.be'],
            array_column($resolved, 'email')
        );
    }

    /**
     * The deduplication works on the NORMALISED address, and at the freeze
     * (issue #999): the resolution returns the member and the contact, the
     * send writes that address ONE message, concerning the member.
     */
    public function testAContactThatIsAlsoAMembersDeskAddressIsOneMessageConcerningTheMember(): void
    {
        $this->createMember('chef@test.be');
        $this->contactGroup($this->listId, 'Le même', ['  CHEF@Test.BE ']);

        $resolved = $this->listService->resolveMembersForYears('custom', $this->listId, null, [$this->scoutYearId]);
        $this->assertCount(2, $resolved, 'a member and a contact: the resolution compares members, not addresses');

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $deliveries = $this->deliveryRepository->findByEmailId($email->id);
        $this->assertCount(1, $deliveries);
        $this->assertSame('chef@test.be', $deliveries[0]->emailAddress);
        $this->assertCount(1, $this->deliveryRepository->findTargetIdsForDelivery($deliveries[0]->id));
    }

    public function testAContactPresentInTwoGroupsIsWrittenToOnce(): void
    {
        $this->contactGroup($this->listId, 'Commune', ['jeunesse@wavre.be']);
        $this->contactGroup($this->listId, 'Fête d\'unité', ['jeunesse@wavre.be', 'cure@paroisse.be']);

        $resolved = $this->listService->resolveMembersForYears('custom', $this->listId, null, [$this->scoutYearId]);
        $this->assertEqualsCanonicalizing(['jeunesse@wavre.be', 'cure@paroisse.be'], array_column($resolved, 'email'));

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $addresses = array_map(
            static fn(Delivery $r): string => (string) $r->emailAddress,
            $this->deliveryRepository->findByEmailId($email->id)
        );
        sort($addresses);
        $this->assertSame(['cure@paroisse.be', 'jeunesse@wavre.be'], $addresses);
    }

    public function testAnUnsubscribedContactIsNeverResolved(): void
    {
        $this->contactGroup($this->listId, 'Partenaires', ['jeunesse@wavre.be', 'cure@paroisse.be']);
        $this->blockService->unsubscribeEverywhere('cure@paroisse.be');

        $resolved = $this->listService->resolveMembersForYears('custom', $this->listId, null, [$this->scoutYearId]);

        $this->assertSame(['jeunesse@wavre.be'], array_column($resolved, 'email'));
    }

    /**
     * §2.3: the years chosen on the email apply to the member groups, and
     * the contact groups are always included. A year in which nobody is
     * active resolves the members to nobody and the contacts unchanged.
     */
    public function testTheEmailsYearChangesTheMembersAndNeverTheContacts(): void
    {
        $this->createMember('chef@test.be');
        $this->contactGroup($this->listId, 'Commune', ['jeunesse@wavre.be']);
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current)
             VALUES ('2099-2100', '2099-09-01', '2100-08-31', 0)"
        );
        $emptyYearId = (int) $this->pdo->lastInsertId();

        $this->assertEqualsCanonicalizing(
            ['chef@test.be', 'jeunesse@wavre.be'],
            array_column(
                $this->listService->resolveMembersForYears('custom', $this->listId, null, [$this->scoutYearId]),
                'email'
            )
        );
        $this->assertSame(
            [['member_id' => null, 'email' => 'jeunesse@wavre.be', 'scout_year_id' => null]],
            $this->listService->resolveMembersForYears('custom', $this->listId, null, [$emptyYearId])
        );
        // Two years at once: the contact still arrives once, not per year.
        $this->assertCount(
            2,
            $this->listService->resolveMembersForYears(
                'custom',
                $this->listId,
                null,
                [$emptyYearId, $this->scoutYearId]
            )
        );
    }

    /**
     * The numbers of the list's page: the total is the send's own count,
     * and it is not members + contacts — an unsubscribed contact receives
     * nothing, and a contact who is a member's address is one recipient.
     */
    public function testTheSummaryCountsLikeTheSendAndPerBlock(): void
    {
        $this->createMember('chef@test.be');
        $this->createMember('autre.chef@test.be');
        $this->pdo->exec("INSERT INTO functions (desk_code, label, role) VALUES ('TRES', 'Trésorier', 'identified')");
        $treasurerFunction = (int) $this->pdo->lastInsertId();
        $this->createMember('tresorier@test.be', $treasurerFunction);
        $treasurerGroup = $this->blockService->createMemberGroup($this->listId, [$treasurerFunction], [], [], null)->id;
        $contacts = $this->contactGroup(
            $this->listId,
            'Partenaires',
            ['jeunesse@wavre.be', 'cure@paroisse.be', 'chef@test.be']
        );
        $this->blockService->unsubscribeEverywhere('cure@paroisse.be');

        $summary = $this->listService->summariseList($this->listId, $this->scoutYearId);

        $this->assertSame(3, $summary['members']);
        $this->assertSame(3, $summary['contacts']);
        $this->assertSame(1, $summary['contacts_unsubscribed']);
        // Three members' addresses, plus the one active contact who is not
        // a member: four messages — what the send writes.
        $this->assertSame(4, $summary['total']);
        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);
        $this->assertCount($summary['total'], $this->deliveryRepository->findByEmailId($email->id));
        $this->assertSame(
            [
                $this->memberGroupId => ['count' => 2, 'unsubscribed' => 0],
                $treasurerGroup => ['count' => 1, 'unsubscribed' => 0],
                $contacts => ['count' => 3, 'unsubscribed' => 1],
            ],
            $summary['blocks']
        );
    }

    public function testTheSummaryOfAnUnknownListIsRefused(): void
    {
        $this->expectException(\Modules\MassMail\Service\MailingListException::class);
        $this->listService->summariseList(999, $this->scoutYearId);
    }

    /**
     * « Voir les destinataires »: deduplicated like the send, without the
     * people who would receive nothing, and every line names the blocks
     * that bring it — both kinds when a contact is a member's address.
     */
    public function testTheRecipientListNamesTheBlocksThatBringEachPerson(): void
    {
        $this->createMember('chef@test.be', null, 'Akela');
        $this->createMember('', null, 'Sans adresse');
        $second = $this->blockService->createMemberGroup($this->listId, [], [$this->sectionId], [], null)->id;
        $contacts = $this->contactGroup($this->listId, 'Partenaires', ['chef@test.be', 'cure@paroisse.be']);
        $this->contactGroup($this->listId, 'Désinscrits', ['parti@exemple.be']);
        $this->blockService->unsubscribeEverywhere('parti@exemple.be');

        $recipients = $this->listService->listRecipients($this->listId, $this->scoutYearId);
        $rows = $recipients['rows'];

        $this->assertSame(['cure@paroisse.be', 'chef@test.be'], array_column($rows, 'email'));
        // Two members designated, one of them without any address.
        $this->assertSame(2, $recipients['targets']);

        [$contact, $member] = $rows;
        $this->assertSame([], $contact['member_ids']);
        $this->assertSame([$contacts], $contact['block_ids']);

        $this->assertCount(1, $member['member_ids']);
        $this->assertSame('Akela Dupont', $member['name']);
        $this->assertSame('Akela', $member['display_name']);
        $this->assertSame([$this->memberGroupId, $second, $contacts], $member['block_ids']);
    }

    /**
     * A member Desk gives no address to is still written to at a personal
     * one — the freeze asks MemberEmailService — so « Voir les
     * destinataires » shows them there, credited with their groups by
     * member id, and the page's total counts them. A contact carrying that
     * same personal address is the member's row, as it is at the freeze.
     */
    public function testAMemberWithoutDeskAddressIsListedAtTheirPersonalAddress(): void
    {
        $memberId = $this->createMember('', null, 'Perso');
        $this->addSecondaryEmail($memberId, 'perso@test.be');
        $contacts = $this->contactGroup($this->listId, 'Partenaires', ['PERSO@test.be', 'cure@paroisse.be']);

        $rows = $this->listService->listRecipients($this->listId, $this->scoutYearId)['rows'];

        $this->assertSame(['cure@paroisse.be', 'perso@test.be'], array_column($rows, 'email'));
        $this->assertSame([$memberId], $rows[1]['member_ids']);
        $this->assertSame('Perso Dupont', $rows[1]['name']);
        $this->assertSame([$this->memberGroupId, $contacts], $rows[1]['block_ids']);

        $summary = $this->listService->summariseList($this->listId, $this->scoutYearId);
        $this->assertSame(count($rows), $summary['total']);

        // And the send agrees: one row for the member, one for the contact.
        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);
        $this->assertCount(count($rows), $this->deliveryRepository->findByEmailId($email->id));
    }

    /**
     * The list preview and the freeze both exclude a suppressed address,
     * including when it is still a valid member login address.
     */
    public function testAMembersAddressOnTheSuppressionListIsListedLikeTheSendWritesIt(): void
    {
        $memberId = $this->createMember('chef@test.be');
        $this->addSecondaryEmail($memberId, 'perso@test.be');
        $this->suppressedRepository->suppress('perso@test.be');

        $rows = $this->listService->listRecipients($this->listId, $this->scoutYearId)['rows'];

        $this->assertSame(['chef@test.be'], array_column($rows, 'email'));
        $this->assertSame(1, $this->listService->summariseList($this->listId, $this->scoutYearId)['total']);
        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);
        $this->assertCount(1, $this->deliveryRepository->findByEmailId($email->id));
    }

    /**
     * One row per MESSAGE (issue #999): a member with two addresses is two
     * rows, both theirs, and a contact holding the second one is that
     * member's row, credited with both groups — not a third.
     */
    public function testAContactOnAMembersSecondAddressIsListedAsThatMember(): void
    {
        $memberId = $this->createMember('chef@test.be');
        $this->addSecondaryEmail($memberId, 'perso@test.be');
        $contacts = $this->contactGroup($this->listId, 'Le même', ['PERSO@test.be']);

        $rows = $this->listService->listRecipients($this->listId, $this->scoutYearId)['rows'];

        $this->assertSame(['chef@test.be', 'perso@test.be'], array_column($rows, 'email'));
        $this->assertSame([[$memberId], [$memberId]], array_column($rows, 'member_ids'));
        $this->assertSame([$this->memberGroupId], $rows[0]['block_ids']);
        $this->assertSame([$this->memberGroupId, $contacts], $rows[1]['block_ids']);
        $this->assertSame(2, $this->listService->summariseList($this->listId, $this->scoutYearId)['total']);
    }

    /**
     * Two designated siblings on one family address: ONE row naming both,
     * and two members designated (issue #999 — the dialog counts messages
     * and names the targets).
     */
    public function testAFamilyAddressIsOneRowNamingEveryMemberItConcerns(): void
    {
        $this->createMember('famille@test.be', null, 'Alice');
        $this->createMember('famille@test.be', null, 'Bob');

        $recipients = $this->listService->listRecipients($this->listId, $this->scoutYearId);

        $this->assertCount(1, $recipients['rows']);
        $this->assertSame('Alice Dupont, Bob Dupont', $recipients['rows'][0]['name']);
        $this->assertNull($recipients['rows'][0]['display_name']);
        $this->assertCount(2, $recipients['rows'][0]['member_ids']);
        $this->assertSame(2, $recipients['targets']);
        $this->assertSame(1, $this->listService->summariseList($this->listId, $this->scoutYearId)['total']);
        $this->assertSame(2, $this->listService->summariseList($this->listId, $this->scoutYearId)['members']);
    }

    /**
     * A member with no usable address at all receives nothing: neither
     * listed nor counted in the total — though still one of the members
     * the groups designate, which is what `members` and the per-block
     * counts answer.
     */
    public function testAMemberWithoutAnyUsableAddressIsNeitherListedNorCounted(): void
    {
        $this->createMember('chef@test.be');
        $this->createMember('', null, 'Sans adresse');
        $this->contactGroup($this->listId, 'Partenaires', ['cure@paroisse.be']);

        $rows = $this->listService->listRecipients($this->listId, $this->scoutYearId)['rows'];
        $summary = $this->listService->summariseList($this->listId, $this->scoutYearId);

        $this->assertSame(['cure@paroisse.be', 'chef@test.be'], array_column($rows, 'email'));
        $this->assertSame(2, $summary['total']);
        $this->assertSame(count($rows), $summary['total']);
        $this->assertSame(2, $summary['members']);
    }

    /**
     * A contact is frozen as a recipient of its own: no member, no scout
     * year, no member_emails row and no audience row — the shape that
     * tells it apart from an external mail-merge recipient.
     */
    public function testAContactIsFrozenAsItsOwnRecipient(): void
    {
        $this->createMember('chef@test.be');
        $this->contactGroup($this->listId, 'Commune', ['jeunesse@wavre.be']);

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $recipients = $this->deliveryRepository->findByEmailId($email->id);
        $this->assertCount(2, $recipients);

        $external = $this->recipientFor($recipients, 'jeunesse@wavre.be');
        // A message concerning no target — no history, no notification.
        $this->assertSame([], $this->deliveryRepository->findTargetIdsForDelivery($external->id));
        $this->assertNull($external->memberEmailId);
        $this->assertNull($external->audienceRowId);
        $this->assertSame(Delivery::STATUS_PENDING, $external->status);
    }

    /**
     * The other direction of the same decision: an address suppressed by a
     * mail-merge unsubscribe is not written to through a list either, and
     * the row says why rather than quietly disappearing.
     */
    public function testAContactSuppressedElsewhereIsFrozenAsAnExplicitError(): void
    {
        $this->contactGroup($this->listId, 'Commune', ['jeunesse@wavre.be']);
        // Suppressed AFTER the file was applied, so the row itself is still
        // active: only the freeze's own check stands between it and a send.
        $this->suppressedRepository->suppress('jeunesse@wavre.be');

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $recipient = $this->recipientFor($this->deliveryRepository->findByEmailId($email->id), 'jeunesse@wavre.be');
        $this->assertSame(Delivery::STATUS_ERROR, $recipient->status);
        $this->assertSame('Adresse désinscrite des emails groupés', $recipient->errorMessage);
    }

    /**
     * **The one hole the member-side filter cannot cover** (roadmap
     * IT-05). `MemberEmailService::resolveValidAddressesForMassMail()`
     * drops blocked addresses, but it never sees a contact: a contact
     * group carries addresses that belong to no member. Without
     * this branch, an address the far end has refused twice goes on being
     * written to through a list — which is the reputation damage the
     * whole feature exists to stop.
     *
     * Frozen as an explicit error row rather than silently dropped, like
     * the suppression above, so the tracking page says why.
     */
    public function testABounceBlockedContactIsFrozenAsAnExplicitError(): void
    {
        $this->contactGroup($this->listId, 'Commune', ['jeunesse@wavre.be']);

        $t = new \DateTimeImmutable('2026-03-01 09:00:00');
        // Vouched for by the module, as `SendBatchHandler` does for its
        // own recipients: a contact is one a staff member's file brought,
        // it lives in a table the core cannot read, and so the core's
        // « is this address on file? » cannot answer for it.
        $this->bounceStates->recordSend('jeunesse@wavre.be', $t, true);
        $state = $this->bounceStates->record(
            'jeunesse@wavre.be',
            \Core\Mail\Feedback\Bounce\BounceCategory::NoSuchAddress,
            \Core\Mail\Feedback\Bounce\BounceSeverity::Permanent,
            '5.1.1',
            $t->modify('+1 minute'),
            [$this->bounceStates->markerFor('jeunesse@wavre.be', $t->modify('+1 minute'))]
        );
        self::assertNotNull($state);
        $this->bounceStates->block($state->id, $t->modify('+2 minutes'));

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $recipient = $this->recipientFor($this->deliveryRepository->findByEmailId($email->id), 'jeunesse@wavre.be');
        $this->assertSame(Delivery::STATUS_ERROR, $recipient->status);
        $this->assertSame('Adresse suspendue après des refus répétés', $recipient->errorMessage);
    }

    /**
     * **The same hole, through the other list type** — and this one the
     * list-path check above does not cover.
     *
     * A mail-merge audience row without a « Tiers » carries a raw address:
     * `AudienceImportService` writes one whenever an imported line has an
     * « Email » column and no member match. Nothing else filters it. The
     * member branch of the freeze goes through
     * `resolveValidAddressesForMassMail()`, which drops blocked
     * addresses — but only for rows that HAVE a member. And
     * `MailService::send()`'s own gate never fires, because merge
     * recipients do not vouch for their recipient.
     *
     * So an address suspended after two permanent bounces went on being
     * written to through a merge campaign: exactly the « keeps being
     * written to through a list » the list-path check was added to close,
     * arriving by the door next to it.
     *
     * Written HERE rather than in `MassMailServiceTest` on purpose: that
     * class builds its `MassMailService` without a `BounceStateRepository`,
     * so `$this->bounces?->isBlocked()` short-circuits to null there and
     * the test would pass whatever the freeze did.
     */
    public function testABounceBlockedRawAddressIsFrozenInAMergeCampaignToo(): void
    {
        $t = new \DateTimeImmutable('2026-03-01 09:00:00');
        $this->bounceStates->recordSend('jeunesse@wavre.be', $t, true);
        $state = $this->bounceStates->record(
            'jeunesse@wavre.be',
            \Core\Mail\Feedback\Bounce\BounceCategory::NoSuchAddress,
            \Core\Mail\Feedback\Bounce\BounceSeverity::Permanent,
            '5.1.1',
            $t->modify('+1 minute'),
            [$this->bounceStates->markerFor('jeunesse@wavre.be', $t->modify('+1 minute'))]
        );
        self::assertNotNull($state);
        $this->bounceStates->block($state->id, $t->modify('+2 minutes'));

        $audienceId = $this->audienceRepository->createAudience(
            'test.xlsx',
            'Feuille1',
            ['Email', 'Prenom'],
            1,
            null
        );
        $this->audienceRepository->createRow(
            $audienceId,
            2,
            null,
            'jeunesse@wavre.be',
            ['Email' => 'jeunesse@wavre.be', 'Prenom' => 'Emma']
        );

        $email = $this->massMailService->createDraft(
            'Infos pour {{Prenom}}',
            '<p>Bonjour {{Prenom}}</p>',
            $this->sectionId,
            Email::LIST_TYPE_MAIL_MERGE,
            null,
            null,
            [],
            null,
            new SenderAuthorization(true, [], null),
            $audienceId
        );
        $this->massMailService->moveToTest($email->id, null);
        $this->massMailService->startSending($email->id, null);

        // §2.3: a row's suspended addresses are left out, and a row left
        // with none produces no message — the tracking page names the line.
        $this->assertSame([], $this->deliveryRepository->findByEmailId($email->id));
        $this->assertSame(
            [['label' => 'Adresse du fichier', 'row_index' => 2]],
            $this->massMailService->getTrackingData($email->id)['unsent']
        );
    }

    /**
     * A member whose only address they unsubscribed: no message, and the
     * journal says « désinscrite », not « Adresse invalide » — the address
     * is fine, the person asked (review of #1030).
     */
    public function testAMemberWhoseOnlyAddressIsUnsubscribedIsNotReportedAsInvalid(): void
    {
        $memberId = $this->createMember('chef@test.be');
        $repository = new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption);
        $repository->findOrCreateDeskOverride($memberId, 'chef@test.be');
        $this->suppressedRepository->suppress('chef@test.be');

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $this->assertSame([], $this->deliveryRepository->findByEmailId($email->id));
        $line = $this->pdo->query("SELECT description FROM event_log WHERE event_type = 'target_not_sent'")->fetchColumn();
        $this->assertStringContainsString('Adresse désinscrite des emails groupés', (string) $line);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inactiveAddressRefusals')]
    public function testAnInactiveAddressHasItsOwnRefusalReason(
        bool $merge,
        ?string $suppressed,
        string $reason
    ): void {
        $memberId = $this->createMember('chef@test.be');
        $repository = new MemberEmailRepository($this->pdo, $this->encryption);
        $row = $repository->findOrCreateDeskOverride($memberId, 'chef@test.be');
        $repository->markInactive($row->id);
        if ($suppressed !== null) {
            if ($suppressed !== 'chef@test.be') {
                $this->addSecondaryEmail($memberId, $suppressed);
            }
            $this->suppressedRepository->suppress($suppressed);
        }

        if ($merge) {
            $audienceId = $this->audienceRepository->createAudience('test.xlsx', 'Feuille1', ['Tiers'], 1, null);
            $this->audienceRepository->createRow($audienceId, 2, $memberId, null, ['Tiers' => 'DESK']);
            $draft = $this->massMailService->createDraft(
                'Sujet',
                '<p>Corps</p>',
                $this->sectionId,
                Email::LIST_TYPE_MAIL_MERGE,
                null,
                null,
                [$this->scoutYearId],
                null,
                new SenderAuthorization(true, [], null),
                $audienceId
            );
            $email = $this->massMailService->moveToTest($draft->id, null);
        } else {
            $email = $this->sendableEmail();
        }
        $this->massMailService->startSending($email->id, null);

        $entries = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'target_not_sent'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $reported = array_map(static fn(array $entry): array => [
            json_decode($entry['context'], true)['reason'] ?? null,
            str_ends_with($entry['description'], ' — ' . $reason),
        ], $entries);
        $this->assertSame(
            [[], [[$reason, true]]],
            [$this->deliveryRepository->findByEmailId($email->id), $reported]
        );
    }

    public static function inactiveAddressRefusals(): iterable
    {
        foreach (['list' => false, 'mail merge' => true] as $label => $merge) {
            yield $label . ': inactive only' => [$merge, null, 'Adresse désactivée'];
            yield $label . ': inactive and suppressed' => [
                $merge, 'chef@test.be', 'Adresse désinscrite des emails groupés',
            ];
            yield $label . ': another address suppressed' => [
                $merge, 'other@test.be', 'Adresse désinscrite des emails groupés',
            ];
        }
    }

    /**
     * **« Adresse invalide » pour une adresse parfaitement valide.**
     *
     * When a member's every address is blocked,
     * `resolveValidAddressesForMassMail()` returns `[]` — and the freeze
     * read that emptiness as « this member has no address », reporting
     * « Adresse invalide » on the tracking page and in the journal. A chef
     * d'unité then hunts for a typo in an address that is well formed and
     * worked until last month, instead of going to the Rebonds page and
     * lifting the suspension.
     *
     * The case became reachable the moment `isOnFile()` learned to
     * recognise Desk addresses: before that a Desk-only member could never
     * be blocked at all. It is now the commonest shape of member on the
     * site.
     */
    public function testAMemberWhoseOnlyAddressIsSuspendedIsNotReportedAsInvalid(): void
    {
        $memberId = $this->createMember('chef@test.be');

        $t = new \DateTimeImmutable('2026-03-01 09:00:00');
        $this->bounceStates->recordSend('chef@test.be', $t, true);
        $state = $this->bounceStates->record(
            'chef@test.be',
            \Core\Mail\Feedback\Bounce\BounceCategory::NoSuchAddress,
            \Core\Mail\Feedback\Bounce\BounceSeverity::Permanent,
            '5.1.1',
            $t->modify('+1 minute'),
            [$this->bounceStates->markerFor('chef@test.be', $t->modify('+1 minute'))]
        );
        self::assertNotNull($state);
        $this->bounceStates->block($state->id, $t->modify('+2 minutes'));

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        // No message — a message always has an address — and a target left
        // without one, whose journal line says WHY.
        $this->assertSame([], $this->deliveryRepository->findByEmailId($email->id));
        $this->assertSame([$memberId], array_map(
            static fn($t) => $t->memberId,
            $this->targetRepository->findByEmailId($email->id)
        ));
        $line = $this->pdo->query("SELECT description FROM event_log WHERE event_type = 'target_not_sent'")->fetchColumn();
        $this->assertStringContainsString(
            'Adresse suspendue après des refus répétés',
            (string) $line,
            'the address is not malformed — saying so costs the reader the one page that would help.'
        );
    }

    /** And an address that never bounced goes through untouched. */
    public function testAContactThatNeverBouncedIsStillSendable(): void
    {
        $this->contactGroup($this->listId, 'Commune', ['jeunesse@wavre.be']);

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $recipient = $this->recipientFor($this->deliveryRepository->findByEmailId($email->id), 'jeunesse@wavre.be');
        $this->assertSame(Delivery::STATUS_PENDING, $recipient->status);
    }

    /**
     * D2, end to end: the unsubscribe link at the foot of a mail sent to
     * one list flags the same address in EVERY group of EVERY list.
     */
    public function testUnsubscribingFromOneListReachesEveryGroup(): void
    {
        $secondListId = $this->listService->createCustomList(
            'Autre liste',
            'Une autre liste qui écrit à la commune.',
            null
        )->id;
        $first = $this->contactGroup($this->listId, 'Commune', ['jeunesse@wavre.be']);
        $sameList = $this->contactGroup($this->listId, 'Fête', ['jeunesse@wavre.be']);
        $other = $this->contactGroup($secondListId, 'Commune de Wavre', ['jeunesse@wavre.be']);

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);
        $recipient = $this->recipientFor($this->deliveryRepository->findByEmailId($email->id), 'jeunesse@wavre.be');

        $token = $this->deliveryRepository->unsubscribeTokenFor($recipient);

        $response = $this->unsubscribeController()->unsubscribe(
            new Request('POST', '/mass-mail/unsubscribe/' . $recipient->id, ['token' => $token], [], [], []),
            ['id' => (string) $recipient->id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $this->contactRepository->countForBlock($first)['unsubscribed']);
        $this->assertSame(1, $this->contactRepository->countForBlock($sameList)['unsubscribed']);
        $this->assertSame(1, $this->contactRepository->countForBlock($other)['unsubscribed']);
        // And the address is suppressed for the mail-merge path too: the
        // person asked the unit to stop, not one of its lists.
        $this->assertTrue($this->suppressedRepository->isSuppressed('jeunesse@wavre.be'));
    }

    /**
     * @param Delivery[] $recipients
     */
    private function recipientFor(array $recipients, string $address): Delivery
    {
        foreach ($recipients as $recipient) {
            if ($recipient->emailAddress === $address) {
                return $recipient;
            }
        }

        $this->fail("no recipient frozen for {$address}");
    }

    private function sendableEmail(): Email
    {
        $email = $this->massMailService->createDraft(
            'Sujet',
            '<p>Corps</p>',
            $this->sectionId,
            'custom',
            $this->listId,
            null,
            [$this->scoutYearId],
            null,
            new SenderAuthorization(true, [], null)
        );
        return $this->massMailService->moveToTest($email->id, null);
    }

    /**
     * The freeze compares every address of every target with every
     * contact: a contact matching a member's SECOND address is that
     * member's message, not a second mail.
     */
    public function testAContactMatchingAMembersSecondAddressIsNotASecondMail(): void
    {
        $memberId = $this->createMember('chef@test.be');
        $this->addSecondaryEmail($memberId, 'perso@test.be');
        $this->contactGroup($this->listId, 'Le même', ['PERSO@test.be']);

        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $recipients = $this->deliveryRepository->findByEmailId($email->id);
        $addresses = array_map(
            static fn(Delivery $r): string => mb_strtolower((string) $r->emailAddress),
            $recipients
        );

        $this->assertSame(['chef@test.be', 'perso@test.be'], $addresses);
        // The one message kept concerns the member, not a nameless contact.
        $this->assertNotSame(
            [],
            $this->deliveryRepository->findTargetIdsForDelivery($this->recipientFor($recipients, 'perso@test.be')->id)
        );
    }

    /**
     * A member's own unsubscribe deactivates their member_emails row and
     * nothing else — so without the suppression write, a chief's file
     * carrying that same address tomorrow would write to somebody who
     * asked the unit to stop.
     */
    public function testAMembersUnsubscribeAlsoClosesTheContactPath(): void
    {
        $memberId = $this->createMember('chef@test.be');
        $email = $this->sendableEmail();
        $this->massMailService->startSending($email->id, null);

        $recipient = $this->recipientFor($this->deliveryRepository->findByEmailId($email->id), 'chef@test.be');
        $this->assertNotNull($recipient->memberEmailId, 'a member recipient, unsubscribing through member_emails');

        $token = $this->deliveryRepository->unsubscribeTokenFor($recipient);
        $this->unsubscribeController()->unsubscribe(
            new Request('POST', '/mass-mail/unsubscribe/' . $recipient->id, ['token' => $token], [], [], []),
            ['id' => (string) $recipient->id]
        );

        $this->assertTrue($this->suppressedRepository->isSuppressed('chef@test.be'));

        // And the row a file brings afterwards is born unsubscribed, so the
        // screen says so instead of counting an address the send refuses.
        $blockId = $this->contactGroup($this->listId, 'Anciens chefs', ['chef@test.be']);
        $this->assertNotNull($this->contactRepository->findForBlock($blockId)[0]->unsubscribedAt);
        // The member is still WHO the list designates — resolution reads
        // the criteria, not an address's fate — but the new row is not a
        // second entry beside them.
        $resolved = $this->listService->resolveMembersForYears('custom', $this->listId, null, [$this->scoutYearId]);
        $this->assertCount(1, $resolved);
        $this->assertSame($memberId, $resolved[0]['member_id']);
    }

    /**
     * A contact group created the way the dialog's « Enregistrer » does.
     *
     * @param string[] $emails
     * @return int the block id
     */
    private function contactGroup(int $listId, string $name, array $emails): int
    {
        return $this->contactGroups->createGroup(
            $listId,
            $name,
            array_map(static fn(string $e): array => ['name' => null, 'email' => $e], $emails),
            null
        )->id;
    }

    private function createMember(string $email, ?int $functionId = null, string $firstName = 'Jean'): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years
                (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted,
                 email_blind_index, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $memberId,
            $this->scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function)
             VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId ?? $this->functionId, $this->sectionId]);

        return $memberId;
    }

    /** A confirmed secondary address, as the account page would leave it. */
    private function addSecondaryEmail(int $memberId, string $email): int
    {
        return (new MemberEmailRepository($this->pdo, $this->encryption))->create(
            $memberId,
            $email,
            MemberEmail::SOURCE_MANUAL,
            MemberEmail::STATUS_VALID,
            null,
            null
        );
    }

    private function unsubscribeController(): UnsubscribeController
    {
        return new UnsubscribeController(
            $this->createStub(Environment::class),
            $this->deliveryRepository,
            $this->memberEmailService,
            $this->suppressedRepository,
            $this->blockService
        );
    }

    private function buildMemberEmailService(
        SectionService $sectionService,
        MemberService $memberService
    ): MemberEmailService {
        return new MemberEmailService(
            new MemberEmailRepository($this->pdo, $this->encryption),
            $this->createStub(MailService::class),
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $this->createStub(Environment::class)),
            new JournalService(new JournalRepository($this->pdo)),
            $sectionService,
            $memberService,
            new ScoutYearService($this->pdo),
            'https://example.test',
            'Test Unité',
            new \Core\Member\EmailDomainValidator(),
            // As `public/index.php` wires it. Without this the bounce
            // filter inside `resolveValidAddressesForMassMail()` short
            // circuits on `?->` and every test touching it passes
            // whatever the filter does.
            new \Core\Mail\Feedback\Bounce\BounceService(
                new \Core\Mail\Feedback\Bounce\BounceStateRepository($this->pdo, $this->encryption)
            )
        );
    }
}
