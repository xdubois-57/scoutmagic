<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\MassMail\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\Import\FunctionRepository;
use Core\Import\ImportJournalRepository;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberEmailService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Core\File\FileRepository;
use Modules\MassMail\Repository\AudienceRepository;
use Core\Http\Request;
use Core\Http\Router;
use Core\Module\ModuleManifest;
use Modules\MassMail\Controller\MassMailController;
use Modules\MassMail\Repository\Email;
use Modules\MassMail\Repository\EmailAttachmentRepository;
use Modules\MassMail\Repository\EmailRepository;
use Modules\MassMail\Repository\MailingListRepository;
use Modules\MassMail\Repository\MemberResolutionRepository;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\TargetRepository;
use Modules\MassMail\Repository\SuppressedAddressRepository;
use Modules\MassMail\Service\MailingListService;
use Modules\MassMail\Api\MassMailException;
use Modules\MassMail\Service\MassMailService;
use Modules\MassMail\Service\MergeDraftService;
use Modules\MassMail\Service\MergeRenderer;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\MassMail\MassMailTestHelper;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * Turning somebody else's rows into a mail-merge draft.
 *
 * What matters here is not that a draft appears — MassMailService is
 * already tested for that — but the four decisions this service makes on
 * the way: one row stays one row (never merged by address), member_id is
 * written when the caller gives one and never looked up from an address,
 * the audience is indistinguishable from an imported one (so the existing
 * retention and composer keep working), and mass_mail's own authorization
 * refuses rather than this service deciding anything itself.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MergeDraftServiceTest extends TestCase
{
    private \PDO $pdo;
    private MergeDraftService $service;
    private AudienceRepository $audienceRepository;
    private EmailRepository $emailRepository;
    private int $sectionId;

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
        $scoutYearService = new ScoutYearService($this->pdo);

        $this->audienceRepository = new AudienceRepository($this->pdo, $encryption);
        $this->emailRepository = new EmailRepository($this->pdo);

        $massMailService = new MassMailService(
            $this->emailRepository,
            new DeliveryRepository($this->pdo, $encryption),
            new TargetRepository($this->pdo),
            new EmailAttachmentRepository($this->pdo),
            new FileRepository($this->pdo),
            new MailingListService(
                new MailingListRepository($this->pdo),
                new MemberResolutionRepository($this->pdo, $encryption),
                $sectionService,
                new FunctionRepository($this->pdo)
            ),
            $memberService,
            new MemberEmailService(
                new MemberEmailRepository($this->pdo, $encryption),
                $this->createStub(MailService::class),
                EmailTemplateRendererFactory::overTestDatabase($this->pdo, $this->createStub(\Twig\Environment::class)),
                new JournalService(new JournalRepository($this->pdo)),
                $sectionService,
                $memberService,
                $scoutYearService,
                'https://example.test',
                'Test Unité'
            ),
            $sectionService,
            $this->createStub(MailService::class),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new HtmlSanitizer(),
            $scoutYearService,
            new ImportJournalRepository($this->pdo),
            sys_get_temp_dir(),
            $this->audienceRepository,
            new MemberResolutionRepository($this->pdo, $encryption),
            new SuppressedAddressRepository($this->pdo),
            new MergeRenderer()
        );

        $this->service = new MergeDraftService(
            $massMailService,
            $this->audienceRepository,
            \Tests\Modules\MassMail\MassMailAccessFactory::create($this->pdo, $encryption, $sectionService),
            $memberService,
            $sectionService
        );

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', {$branchId}, 'Meute A')");
        $this->sectionId = (int) $this->pdo->lastInsertId();
    }

    public function testItReturnsTheComposerUrlOfARealMailMergeDraft(): void
    {
        $url = $this->createDraft([
            ['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be', 'Taille' => 'M']],
        ]);

        $this->assertMatchesRegularExpression('#^/mass-mail/\d+$#', $url);

        $email = $this->emailRepository->findById((int) substr($url, strrpos($url, '/') + 1));
        $this->assertNotNull($email);
        $this->assertSame(Email::LIST_TYPE_MAIL_MERGE, $email->listType);
        $this->assertNotNull($email->audienceId);
        // A draft is a draft: nothing is sent, and the body is left empty
        // for the person to write.
        $this->assertSame('', $email->bodyHtml);
    }

    /**
     * The contract says « the draft's edit URL », and for a long time it
     * lied: `/mass-mail/{id}` was a JSON entry point, so every caller —
     * news's « Écrire aux répondants » and finance's campaign reminder
     * alike — redirected a chief to a raw payload.
     *
     * Asserted against mass_mail's REAL manifest rather than against a
     * written-down path: what makes the URL a page is that the module
     * declares a GET route for it that renders one (a breadcrumb is what
     * `Tests\Core\View\UxConventionsTest` uses as the marker, for the
     * same reason). Checked here, once, on the single implementation both
     * callers go through — neither of them can be repaired without the
     * other.
     */
    public function testTheUrlItReturnsIsAPageAndNotAJsonEndpoint(): void
    {
        $url = $this->createDraft([
            ['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be', 'Taille' => 'M']],
        ]);

        $manifest = ModuleManifest::fromFile(dirname(__DIR__, 4) . '/modules/mass_mail/module.json');
        $router = new Router();
        foreach ($manifest->routes as $route) {
            $router->addRoute($route['method'], $route['path'], $route['controller'], $route['action'], $route['role_min'], $route['breadcrumb'] ?? null);
        }

        $resolved = $router->resolve(new Request('GET', $url, [], [], [], []));

        $this->assertNotNull($resolved, "the URL handed to both callers resolves to no route at all: {$url}");
        $this->assertSame('show', $resolved->action);
        $this->assertSame(MassMailController::class, $resolved->controllerClass);
        $this->assertNotNull($resolved->breadcrumb, 'a JSON endpoint declares no breadcrumb; a page does');
    }

    public function testTheAudienceCarriesTheColumnsAndTheAnswers(): void
    {
        $url = $this->createDraft([
            ['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be', 'Taille' => 'M']],
            ['email' => 'b@test.be', 'values' => ['Contact' => 'b@test.be', 'Taille' => 'L']],
        ]);

        $audience = $this->audienceRepository->findById($this->audienceIdOf($url));
        $this->assertNotNull($audience);
        $this->assertSame(['Contact', 'Taille'], $audience->columns);
        $this->assertSame(2, $audience->rowCount);

        $rows = $this->audienceRepository->findRowsByAudience($audience->id);
        $this->assertSame('M', $rows[0]->data['Taille']);
        $this->assertSame('L', $rows[1]->data['Taille']);
    }

    public function testTheAddressIsTheAnswersOwnAndNeverAMember(): void
    {
        $url = $this->createDraft([
            ['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be']],
        ]);

        $rows = $this->audienceRepository->findRowsByAudience($this->audienceIdOf($url));

        // member_id stays null on purpose: resolving it would send to every
        // address that member ever registered, and the person answered with
        // one precise address.
        $this->assertNull($rows[0]->memberId);
        $this->assertSame('a@test.be', $rows[0]->email);
    }

    /**
     * Issue #999: one row is one communication. Two answers from one
     * family address are two e-mails, each with its own values — merging
     * them, as this service used to, lost the second answer's values.
     */
    public function testTwoAnswersFromOneAddressAreTwoRowsEachWithItsOwnValues(): void
    {
        $url = $this->createDraft([
            ['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be', 'Taille' => 'M']],
            ['email' => ' A@Test.be ', 'values' => ['Contact' => 'A@Test.be', 'Taille' => 'L']],
            ['email' => 'b@test.be', 'values' => ['Contact' => 'b@test.be', 'Taille' => 'S']],
        ]);

        $rows = $this->audienceRepository->findRowsByAudience($this->audienceIdOf($url));

        $this->assertCount(3, $rows);
        $this->assertSame(['M', 'L', 'S'], array_map(fn($r) => $r->data['Taille'], $rows));
        $this->assertSame(['a@test.be', 'A@Test.be', 'b@test.be'], array_map(fn($r) => $r->email, $rows));
        $this->assertSame([2, 3, 4], array_map(fn($r) => $r->rowIndex, $rows), 'numbered like an imported file');
        $this->assertSame(3, $this->audienceRepository->findById($this->audienceIdOf($url))?->rowCount);
    }

    /**
     * A row with a member_id means what a Tiers means in an imported file:
     * the row belongs to that member, and its messages go to the
     * addresses known for them — so its own address is not kept, exactly
     * as an imported Tiers row keeps no Email.
     */
    public function testARowWithAMemberIsWrittenWithThatMemberAndNoAddressOfItsOwn(): void
    {
        $lucie = $this->createMember('1203456');
        $antoine = $this->createMember('1203457');

        $url = $this->createDraft([
            ['member_id' => $lucie, 'email' => 'famille@test.be', 'values' => ['Contact' => 'Lucie', 'Taille' => 'M']],
            ['member_id' => $antoine, 'values' => ['Contact' => 'Antoine', 'Taille' => 'S']],
            ['email' => 'famille@test.be', 'values' => ['Contact' => 'famille@test.be', 'Taille' => 'L']],
        ]);

        $rows = $this->audienceRepository->findRowsByAudience($this->audienceIdOf($url));

        $this->assertCount(3, $rows, 'two children of one family, and the family address: three rows');
        $this->assertSame($lucie, $rows[0]->memberId);
        $this->assertNull($rows[0]->email);
        $this->assertSame('M', $rows[0]->data['Taille']);
        $this->assertSame($antoine, $rows[1]->memberId, 'a member row needs no address at all');
        $this->assertNull($rows[1]->email);
        $this->assertNull($rows[2]->memberId, 'an address alone is never resolved to a member');
        $this->assertSame('famille@test.be', $rows[2]->email);
    }

    public function testANullMemberIdIsARowWithoutAMember(): void
    {
        $url = $this->createDraft([
            ['member_id' => null, 'email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be']],
        ]);

        $rows = $this->audienceRepository->findRowsByAudience($this->audienceIdOf($url));
        $this->assertNull($rows[0]->memberId);
        $this->assertSame('a@test.be', $rows[0]->email);
    }

    public function testAnEmptyAddressIsDroppedRatherThanMailed(): void
    {
        $url = $this->createDraft([
            ['email' => '', 'values' => ['Contact' => '']],
            ['email' => 'b@test.be', 'values' => ['Contact' => 'b@test.be']],
        ]);

        $this->assertCount(1, $this->audienceRepository->findRowsByAudience($this->audienceIdOf($url)));
    }

    public function testNobodyToWriteToIsRefusedRatherThanLeavingAnEmptyDraft(): void
    {
        // An empty audience would reach the composer and fail there, after
        // having already written rows nothing will ever purge on time.
        $this->expectException(MassMailException::class);
        $this->createDraft([['email' => '   ', 'values' => []]]);
    }

    public function testAChiefWhoStaffsNoSectionIsRefusedBySendingRules(): void
    {
        // The actor resolves to no member, so mass_mail's own
        // assertSenderSectionAllowed() refuses: this service asserts
        // nothing itself, which is the point — one place decides.
        $this->expectException(MassMailException::class);
        $this->service->createMergeDraft(
            'Réponses',
            'Sujet',
            ['Contact'],
            [['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be']]],
            'chief',
            'stranger@test.be',
            null
        );
    }

    public function testNoDraftSurvivesARefusal(): void
    {
        try {
            $this->service->createMergeDraft(
                'Réponses',
                'Sujet',
                ['Contact'],
                [['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be']]],
                'chief',
                'stranger@test.be',
                null
            );
            $this->fail('expected the send rules to refuse');
        } catch (MassMailException) {
            // The audience row is written before createDraft() runs, so a
            // refusal must not leave a draft behind claiming to reference
            // one. An orphan audience is expected and is what
            // Task\PurgeMergeAudiencesHandler collects after 7 days.
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_emails')->fetchColumn());
        }
    }

    public function testAnInstallationWithNoSectionAtAllIsRefusedClearly(): void
    {
        // Before the first Desk import there is no section to send from,
        // and createDraft() would otherwise be handed a section id of 0
        // and refuse with a message about somebody else's section.
        $this->pdo->exec('DELETE FROM sections');

        $this->expectException(MassMailException::class);
        $this->expectExceptionMessage("Aucune section n'est configurée");
        $this->createDraft([['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be']]]);
    }

    /** #2124: the same default as the composer's, for a draft another module creates. */
    public function testADraftOfAUnitChiefWithNoLinkedMemberStartsFromTheStaffDu(): void
    {
        $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)')
            ->execute(['STAFFDU', 'Staff', 50]);
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)')
            ->execute(['STAFFDU', $branchId, 'Staff']);
        $staffId = (int) $this->pdo->lastInsertId();

        $url = $this->createDraft([['email' => 'a@test.be', 'values' => ['Contact' => 'a@test.be']]]);

        $email = $this->emailRepository->findById((int) substr($url, strrpos($url, '/') + 1));
        $this->assertNotNull($email);
        $this->assertSame($staffId, $email->sectionId);
    }

    // --- fixtures ---

    private function createMember(string $deskId): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        $stmt->execute([$deskId]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<array{email?: string, member_id?: ?int, values: array<string, string>}> $rows
     */
    private function createDraft(array $rows): string
    {
        return $this->service->createMergeDraft(
            'Réponses — Camp 2026',
            'Réponses — Camp 2026',
            ['Contact', 'Taille'],
            $rows,
            // admin: unrestricted sender, so these cases exercise the
            // audience and not the authorization.
            'admin',
            'chef@test.be',
            null
        );
    }

    private function audienceIdOf(string $url): int
    {
        $email = $this->emailRepository->findById((int) substr($url, strrpos($url, '/') + 1));
        \assert($email !== null && $email->audienceId !== null);

        return $email->audienceId;
    }
}
