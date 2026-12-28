<?php

declare(strict_types=1);

namespace Tests\Modules\MassMail\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Http\FlashMessage;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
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
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Core\View\TwigFactory;
use Modules\MassMail\Controller\MassMailController;
use Modules\MassMail\Repository\AudienceRepository;
use Modules\MassMail\Repository\ContactRepository;
use Modules\MassMail\Repository\Email;
use Modules\MassMail\Repository\EmailAttachmentRepository;
use Modules\MassMail\Repository\EmailRepository;
use Modules\MassMail\Repository\ListBlock;
use Modules\MassMail\Repository\ListBlockRepository;
use Modules\MassMail\Repository\MailingListRepository;
use Modules\MassMail\Repository\MemberResolutionRepository;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\TargetRepository;
use Modules\MassMail\Repository\SuppressedAddressRepository;
use Modules\MassMail\Service\AudienceImportService;
use Modules\MassMail\Service\ListBlockService;
use Modules\MassMail\Service\MailingListService;
use Modules\MassMail\Service\MassMailAccessService;
use Modules\MassMail\Service\MassMailService;
use Modules\MassMail\Service\MergeRenderer;
use Modules\MassMail\Service\SenderAuthorization;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\Modules\MassMail\MassMailTestHelper;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * The composition screen of ONE email — the page « Écrire aux répondants »
 * has been promising and never had (ARCHITECTURE.md §8.71bis).
 *
 * Rendered through the REAL templates, so a Twig runtime error (an
 * undefined filter, a renamed property, a partial called with the wrong
 * shape) fails here rather than in a browser. The screen is where a whole
 * unit's mail gets written, and until this file existed no test opened it
 * at all: `MassMailController` had a CSRF spot-check and an error-leak
 * check, and nothing that asked what a chief actually sees.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MassMailPageTest extends TestCase
{
    private \PDO $pdo;
    private MassMailController $controller;
    private MassMailService $massMailService;
    /** @var array<int|string, mixed> what $massMailService was built from */
    private array $massMailServiceArguments;
    private AudienceRepository $audienceRepository;
    private MailingListService $listService;
    private ListBlockRepository $blockRepository;
    private ListBlockService $listBlockService;
    private Environment $twig;
    private int $accountId;
    private int $sectionId;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        MassMailTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([
            $encryption->encrypt('chief@test.com', 'user_accounts.email'),
            $encryption->blindIndex('chief@test.com', 'email'),
        ]);
        $this->accountId = (int) $this->pdo->lastInsertId();

        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', {$branchId}, 'Meute A')");
        $this->sectionId = (int) $this->pdo->lastInsertId();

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
            new FunctionRepository($this->pdo)
        );
        $this->audienceRepository = new AudienceRepository($this->pdo, $encryption);
        $this->listService = $listService;
        $this->blockRepository = new ListBlockRepository($this->pdo);
        $this->listBlockService = new ListBlockService(
            $this->blockRepository,
            new ContactRepository($this->pdo, $encryption),
            new MailingListRepository($this->pdo),
            new JournalService(new JournalRepository($this->pdo))
        );

        $memberEmailService = new MemberEmailService(
            new MemberEmailRepository($this->pdo, $encryption),
            $this->createStub(MailService::class),
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $this->createStub(Environment::class)),
            new JournalService(new JournalRepository($this->pdo)),
            $sectionService,
            $memberService,
            new ScoutYearService($this->pdo),
            'https://example.test',
            'Test Unité'
        );

        // The composition page asks the mail service what the site's own
        // From is, to fill the « De : » of a test-mode preview when the
        // sender section has no address of its own. An unconfigured mock
        // answers [] there, which is not a shape this method ever returns.
        $mailService = $this->createStub(MailService::class);
        $mailService->method('getDefaultSender')
            ->willReturn(['address' => 'unite@test.be', 'name' => 'Test Unité']);

        $this->massMailServiceArguments = [
            new EmailRepository($this->pdo),
            new DeliveryRepository($this->pdo, $encryption),
            new TargetRepository($this->pdo),
            new EmailAttachmentRepository($this->pdo),
            new FileRepository($this->pdo),
            $listService,
            $memberService,
            $memberEmailService,
            $sectionService,
            $mailService,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new HtmlSanitizer(),
            new ScoutYearService($this->pdo),
            new ImportJournalRepository($this->pdo),
            sys_get_temp_dir(),
            $this->audienceRepository,
            new MemberResolutionRepository($this->pdo, $encryption),
            new SuppressedAddressRepository($this->pdo),
            new MergeRenderer(),
            'importedEmails' => new \Modules\MassMail\Repository\ImportedEmailRepository($this->pdo, $encryption),
        ];
        $this->massMailService = new MassMailService(...$this->massMailServiceArguments);

        $templateDir = dirname(__DIR__, 4) . '/core/View/templates';
        $twig = TwigFactory::create($templateDir, false, ['mass_mail' => dirname(__DIR__, 4) . '/modules/mass_mail/views']);
        $twig->addGlobal('site_name', 'Test Unit');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'chief');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/mass-mail');
        $this->twig = $twig;

        $this->controller = new MassMailController(
            $twig,
            $this->massMailService,
            $listService,
            \Tests\Modules\MassMail\MassMailAccessFactory::create($this->pdo, $encryption, $sectionService),
            $memberService,
            $sectionService,
            new ScoutYearService($this->pdo),
            new ImportJournalRepository($this->pdo),
            new SettingService(new SettingRepository($this->pdo)),
            \Tests\Support\EncryptingUploads::handler(new FileRepository($this->pdo), sys_get_temp_dir()),
            new FileRepository($this->pdo),
            // The REAL importer, not a double. The refusal tested below is
            // the importer's own — a spreadsheet it will not accept — and a
            // mock told to throw would assert that the controller forwards
            // an exception somebody wrote by hand (chantier §3). Only
            // CsrfTest keeps a double here, rightly: it asserts the guard
            // runs BEFORE this service is ever reached.
            new AudienceImportService(
                $this->audienceRepository,
                new MemberResolutionRepository($this->pdo, $encryption),
                new JournalService(new JournalRepository($this->pdo)),
                \Tests\Modules\MassMail\MassMailAccessFactory::create($this->pdo, $encryption, $sectionService)
            ),
            $this->listBlockService,
            creations: new \Core\Creation\CreationGuard(new \Core\Creation\CreationClaimRepository($this->pdo))
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
        AuthSession::login($this->accountId, 'chief@test.com', 'admin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        // $_FILES is global and Request::getFile() reads it directly, so an
        // upload left behind here is an upload the NEXT test believes it
        // received. Cleared with the temporary files it pointed at.
        foreach ($_FILES as $file) {
            if (is_array($file) && is_string($file['tmp_name'] ?? null) && is_file($file['tmp_name'])) {
                @unlink($file['tmp_name']);
            }
        }
        $_FILES = [];
    }

    // -----------------------------------------------------------------
    // The page itself
    // -----------------------------------------------------------------

    public function testTheEmailPageRendersItsSubjectAndItsThreeViews(): void
    {
        $email = $this->createDraft('Fête de section');

        $response = $this->controller->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id]);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Fête de section', $body);
        $this->assertStringContainsString('Composition', $body);
        $this->assertStringContainsString('Destinataires', $body);
        // The « Suivi » tab only appears once there is something to
        // follow — a draft has sent nothing.
        $this->assertStringNotContainsString('>Suivi<', $body);
        $this->assertStringContainsString('action="/mass-mail/' . $email->id . '"', $body);
    }

    /**
     * The whole defect in one assertion: this route used to answer a JSON
     * payload, and « Écrire aux répondants » redirected a chief to it.
     */
    public function testTheEmailPageIsHtmlAndNotTheJsonItUsedToBe(): void
    {
        $email = $this->createDraft('Rappel');

        $page = $this->controller->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id]);

        $this->assertStringContainsString('<!DOCTYPE html>', (string) $page->getBody());
        $this->assertStringNotContainsString('"success"', (string) $page->getBody());
    }

    // -----------------------------------------------------------------
    // Creation, as a page
    // -----------------------------------------------------------------

    public function testTheCreationPageOffersAnEmptyComposer(): void
    {
        $response = $this->controller->createForm($this->get('/mass-mail/new'), []);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Nouvel email', $body);
        $this->assertStringContainsString('action="/mass-mail"', $body);
        $this->assertStringContainsString('Créer le brouillon', $body);
        // Nothing to attach to and nothing to move yet — both wait for the
        // draft to exist.
        $this->assertStringNotContainsString('Passer en mode test', $body);
    }

    public function testCreatingADraftLandsOnItsOwnPage(): void
    {
        $response = $this->controller->create(
            $this->post([
                '_csrf_token' => CsrfGuard::generateToken(),
                'section_id' => (string) $this->sectionId,
                'list' => 'default_section:' . $this->sectionId,
                'scout_year_ids' => [(string) $this->scoutYearId],
                'subject' => 'Première réunion',
                'body_html' => '<p>Bienvenue.</p>',
            ]),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $location = (string) ($response->getHeaders()['Location'] ?? '');
        $this->assertMatchesRegularExpression('~^/mass-mail/\d+$~', $location);
        $created = $this->massMailService->findById((int) substr($location, strrpos($location, '/') + 1));
        $this->assertSame('Première réunion', $created?->subject);
    }

    public function testARefusedCreationKeepsWhatWasTyped(): void
    {
        $response = $this->controller->create(
            $this->post([
                '_csrf_token' => CsrfGuard::generateToken(),
                'section_id' => (string) $this->sectionId,
                'list' => 'default_section:' . $this->sectionId,
                'scout_year_ids' => [(string) $this->scoutYearId],
                'subject' => '',
                'body_html' => '<p>Un texte à ne pas perdre.</p>',
            ]),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Un texte à ne pas perdre.', (string) $response->getBody());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_emails')->fetchColumn());
    }

    public function testAnUnknownEmailAnswersTheSiteFourOhFourPage(): void
    {
        $response = $this->controller->show($this->get('/mass-mail/999'), ['id' => '999']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testTheSuiviTabAppearsOnceTheSendHasStarted(): void
    {
        $email = $this->createDraft('Camp');
        $this->pdo->exec("UPDATE mass_mail_emails SET status = 'sent' WHERE id = {$email->id}");

        $body = (string) $this->controller->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id])->getBody();

        $this->assertStringContainsString('/mass-mail/' . $email->id . '/tracking', $body);
    }

    /**
     * A sent email is not a form any more. The editor is replaced by the
     * message as it went out, and nothing on the page can post a change.
     */
    public function testASentEmailIsShownReadOnly(): void
    {
        $email = $this->createDraft('Déjà parti');
        $this->pdo->exec("UPDATE mass_mail_emails SET status = 'sent' WHERE id = {$email->id}");

        $body = (string) $this->controller->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id])->getBody();

        $this->assertStringContainsString('<fieldset disabled>', $body);
        $this->assertStringNotContainsString('>Enregistrer<', $body);
    }

    // -----------------------------------------------------------------
    // Saving
    // -----------------------------------------------------------------

    public function testSavingTheFormUpdatesTheDraftAndRedirectsBackToItsPage(): void
    {
        $email = $this->createDraft('Avant');

        $response = $this->controller->save(
            $this->post([
                '_csrf_token' => CsrfGuard::generateToken(),
                'section_id' => (string) $this->sectionId,
                'list' => 'default_section:' . $this->sectionId,
                'scout_year_ids' => [(string) $this->scoutYearId],
                'subject' => 'Après',
                'body_html' => '<p>Rendez-vous samedi.</p>',
            ]),
            ['id' => (string) $email->id]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/mass-mail/' . $email->id, $response->getHeaders()['Location'] ?? null);
        $reloaded = $this->massMailService->findById($email->id);
        $this->assertNotNull($reloaded);
        $this->assertSame('Après', $reloaded->subject);
        $this->assertStringContainsString('Rendez-vous samedi.', $reloaded->bodyHtml);
    }

    /**
     * A refused save must give the body back. A mail-merge message is
     * long, and losing it to a missing subject would be unforgivable.
     */
    public function testARefusedSaveRerendersThePageCarryingWhatWasTyped(): void
    {
        $email = $this->createDraft('Avant');

        $response = $this->controller->save(
            $this->post([
                '_csrf_token' => CsrfGuard::generateToken(),
                'section_id' => (string) $this->sectionId,
                'list' => 'default_section:' . $this->sectionId,
                'scout_year_ids' => [(string) $this->scoutYearId],
                'subject' => '',
                'body_html' => '<p>Un très long message qu\'il ne faut pas perdre.</p>',
            ]),
            ['id' => (string) $email->id]
        );

        $this->assertSame(422, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString("qu&#039;il ne faut pas perdre", $body);
        $this->assertSame('Avant', $this->massMailService->findById($email->id)?->subject);
    }

    public function testSavingWithoutAValidCsrfTokenChangesNothing(): void
    {
        $email = $this->createDraft('Intact');

        $response = $this->controller->save(
            $this->post([
                '_csrf_token' => 'nope',
                'section_id' => (string) $this->sectionId,
                'list' => 'default_section:' . $this->sectionId,
                'subject' => 'Modifié',
                'body_html' => '<p>x</p>',
            ]),
            ['id' => (string) $email->id]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Intact', $this->massMailService->findById($email->id)?->subject);
    }

    // -----------------------------------------------------------------
    // Status transitions, as forms
    // -----------------------------------------------------------------

    public function testTheStatusFormMovesADraftToTestAndBack(): void
    {
        $email = $this->createDraft('Bascule');

        $toTest = $this->controller->changeStatus(
            $this->post(['_csrf_token' => CsrfGuard::generateToken(), 'action' => 'to_test']),
            ['id' => (string) $email->id]
        );
        $this->assertSame(302, $toTest->getStatusCode());
        $this->assertSame(Email::STATUS_TEST, $this->massMailService->findById($email->id)?->status);

        $this->controller->changeStatus(
            $this->post(['_csrf_token' => CsrfGuard::generateToken(), 'action' => 'to_draft']),
            ['id' => (string) $email->id]
        );
        $this->assertSame(Email::STATUS_DRAFT, $this->massMailService->findById($email->id)?->status);
    }

    // -----------------------------------------------------------------
    // Deleting an email before it starts (issue #755)
    // -----------------------------------------------------------------

    public function testTheListOffersATrashOnlyBeforeTheSendingStarts(): void
    {
        $statuses = [
            'Brouillon à jeter' => Email::STATUS_DRAFT,
            'Test à jeter' => Email::STATUS_TEST,
            'En cours' => Email::STATUS_SENDING,
            'Parti' => Email::STATUS_SENT,
        ];
        $ids = [];
        foreach ($statuses as $subject => $status) {
            $ids[$subject] = $this->createDraft($subject)->id;
            $this->pdo->prepare('UPDATE mass_mail_emails SET status = ? WHERE id = ?')->execute([$status, $ids[$subject]]);
        }

        $body = (string) preg_replace('/\s+/', ' ', (string) $this->controller->index($this->get('/mass-mail'), [])->getBody());

        foreach ($statuses as $subject => $status) {
            $offered = str_contains($body, 'action="/mass-mail/' . $ids[$subject] . '/delete"');
            $this->assertSame(in_array($status, [Email::STATUS_DRAFT, Email::STATUS_TEST], true), $offered, $subject);
        }
        // The shared confirmation, a concrete question, and a named button.
        $this->assertStringContainsString(
            'data-confirm="Supprimer cet e-mail ? Le brouillon « Brouillon à jeter » et ses données associées seront supprimés définitivement." data-confirm-label="Supprimer"',
            $body
        );
        $this->assertStringContainsString('aria-label="Supprimer l\'e-mail « Test à jeter »"', $body);
    }

    public function testDeletingADraftReturnsToTheListWithoutIt(): void
    {
        $email = $this->createDraft('À supprimer');

        $response = $this->controller->delete(
            $this->post(['_csrf_token' => CsrfGuard::generateToken()]),
            ['id' => (string) $email->id]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/mass-mail', $response->getHeaders()['Location'] ?? null);
        $this->assertNull($this->massMailService->findById($email->id));
    }

    public function testDeletingWithoutAValidCsrfTokenDeletesNothing(): void
    {
        $email = $this->createDraft('Intact');

        $this->controller->delete($this->post(['_csrf_token' => 'nope']), ['id' => (string) $email->id]);

        $this->assertNotNull($this->massMailService->findById($email->id));
    }

    /**
     * A forged POST on an email whose sending started — or that started
     * while the confirmation was open — is refused, and the list says why.
     */
    public function testAForgedDeletionOfAStartedEmailIsRefused(): void
    {
        $email = $this->createDraft('Déjà parti');
        $this->pdo->prepare('UPDATE mass_mail_emails SET status = ? WHERE id = ?')->execute([Email::STATUS_SENDING, $email->id]);

        $response = $this->controller->delete(
            $this->post(['_csrf_token' => CsrfGuard::generateToken()]),
            ['id' => (string) $email->id]
        );

        $this->assertSame('/mass-mail', $response->getHeaders()['Location'] ?? null);
        $this->assertNotNull($this->massMailService->findById($email->id));
        $this->assertSame(
            "Cet e-mail est déjà en cours d'envoi ou a été envoyé et ne peut plus être supprimé.",
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
    }

    /** Through the router: an intendant may not, a chief may (below). */
    public function testAnIntendantIsRefusedTheDeleteRoute(): void
    {
        $email = $this->createDraft('RBAC');
        $path = '/mass-mail/' . $email->id . '/delete';

        AuthSession::login($this->accountId, 'intendant@test.com', 'intendant');
        $refused = $this->frontController('/mass-mail/{id}/delete', 'delete', 'POST')
            ->handle(new Request('POST', $path, [], ['_csrf_token' => CsrfGuard::generateToken()], [], []));
        $this->assertSame(403, $refused->getStatusCode());
        $this->assertNotNull($this->massMailService->findById($email->id));
    }

    public function testAChiefMayUseTheDeleteRoute(): void
    {
        $this->makeCurrentAccountAChiefOfItsSection();
        $email = $this->createDraft('RBAC');
        $path = '/mass-mail/' . $email->id . '/delete';

        AuthSession::login($this->accountId, 'chief@test.com', 'chief');
        $allowed = $this->frontController('/mass-mail/{id}/delete', 'delete', 'POST')
            ->handle(new Request('POST', $path, [], ['_csrf_token' => CsrfGuard::generateToken()], [], []));
        $this->assertSame(302, $allowed->getStatusCode());
        $this->assertNull($this->massMailService->findById($email->id));
    }

    // -----------------------------------------------------------------
    // The « Destinataires » view
    // -----------------------------------------------------------------

    public function testTheRecipientsPageCountsWhoAListWouldReachRightNow(): void
    {
        $email = $this->createDraft('Qui ?');

        $response = $this->controller->recipients($this->get('/mass-mail/' . $email->id . '/recipients'), ['id' => (string) $email->id]);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Meute A', $body);
        $this->assertStringContainsString('ne désigne actuellement personne', $body);
    }

    public function testTheRecipientsPageListsTheMailMergeFileRowByRow(): void
    {
        $audienceId = $this->audienceRepository->createAudience('camp.xlsx', 'Feuille1', ['Email', 'Prénom'], 2, $this->accountId);
        $this->audienceRepository->createRow($audienceId, 2, null, 'kaa@example.test', ['Email' => 'kaa@example.test', 'Prénom' => 'Kaa']);
        $this->audienceRepository->createRow($audienceId, 3, null, 'baloo@example.test', ['Email' => 'baloo@example.test', 'Prénom' => 'Baloo']);
        $email = $this->createMergeDraft('Publipostage', $audienceId);

        $body = (string) $this->controller
            ->recipients($this->get('/mass-mail/' . $email->id . '/recipients'), ['id' => (string) $email->id])
            ->getBody();

        $this->assertStringContainsString('camp.xlsx', $body);
        $this->assertStringContainsString('kaa@example.test', $body);
        $this->assertStringContainsString('Baloo', $body);
    }

    public function testOnceFrozenTheRecipientsPageSendsTheReaderToTheTrackingView(): void
    {
        $email = $this->createDraft('Parti');
        $this->pdo->exec("UPDATE mass_mail_emails SET status = 'sent' WHERE id = {$email->id}");

        $body = (string) $this->controller
            ->recipients($this->get('/mass-mail/' . $email->id . '/recipients'), ['id' => (string) $email->id])
            ->getBody();

        $this->assertStringContainsString('figée', $body);
        $this->assertStringContainsString('/mass-mail/' . $email->id . '/tracking', $body);
    }

    // -----------------------------------------------------------------
    // « Suivi » and « Renvoyer » (issue #999, screen 3)
    // -----------------------------------------------------------------

    /**
     * One line per MESSAGE — its address — then one per member left
     * without any message, « Non envoyée » ; the counts count messages and
     * name the members apart.
     */
    public function testTheTrackingPageListsMessagesAndTheMembersLeftWithoutOne(): void
    {
        $email = $this->createDraft('Week-end');
        $this->pdo->exec("UPDATE mass_mail_emails SET status = 'sending' WHERE id = {$email->id}");
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $deliveries = new DeliveryRepository($this->pdo, $encryption);
        $targets = new TargetRepository($this->pdo);
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('TRK1')");
        $alice = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('TRK2')");
        $charlie = (int) $this->pdo->lastInsertId();
        $aliceTarget = $targets->create($email->id, $alice, $this->scoutYearId);
        $targets->create($email->id, $charlie, $this->scoutYearId);
        $deliveries->linkTargets($deliveries->create($email->id, 'famille.dupont@example.test', 'sent'), [$aliceTarget]);
        $deliveries->linkTargets(
            $deliveries->create($email->id, 'alice.dupont@example.test', 'error', 'Boîte pleine'),
            [$aliceTarget]
        );

        $body = (string) $this->controller
            ->tracking($this->get('/mass-mail/' . $email->id . '/tracking'), ['id' => (string) $email->id])
            ->getBody();

        $this->assertStringContainsString('famille.dupont@example.test', $body);
        $this->assertStringContainsString('Boîte pleine', $body);
        $this->assertStringContainsString('2 messages', $body);
        $this->assertStringContainsString('2 animés ciblés', $body);
        $this->assertStringContainsString('dont 1 sans adresse', $body);
        $this->assertStringContainsString('Non envoyée', $body);
        $this->assertStringContainsString('Aucune adresse valide', $body);
        $this->assertSame(2, substr_count($body, 'mmt-resend-btn'), 'one « Renvoyer » per message, none for the member without one');
    }

    private function aDeliveryInError(): int
    {
        $email = $this->createDraft('Renvoi');

        return (new DeliveryRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->create($email->id, 'x@example.test', 'error', 'Erreur');
    }

    /** Through the router: « Renvoyer » is a chief's, an intendant is refused. */
    public function testAnIntendantIsRefusedTheResendRoute(): void
    {
        $deliveryId = $this->aDeliveryInError();

        AuthSession::login($this->accountId, 'intendant@test.com', 'intendant');
        $refused = $this->frontController('/mass-mail/deliveries/{id}/resend', 'resend', 'POST')
            ->handle(new Request('POST', '/mass-mail/deliveries/' . $deliveryId . '/resend', [], [], [], []));

        $this->assertSame(403, $refused->getStatusCode());
    }

    public function testAChiefReachesTheResendRouteOfAMessage(): void
    {
        $deliveryId = $this->aDeliveryInError();

        AuthSession::login($this->accountId, 'chief@test.com', 'chief');
        $reached = $this->frontController('/mass-mail/deliveries/{id}/resend', 'resend', 'POST')
            ->handle(new Request('POST', '/mass-mail/deliveries/' . $deliveryId . '/resend', [], [], [], []));

        // Reached the controller, which refuses a body without its CSRF
        // token — the JSON body is php://input, out of a test's reach.
        $this->assertSame(400, $reached->getStatusCode());
        $this->assertSame('error', (new DeliveryRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->findById($deliveryId)?->status, 'nothing was resent');
    }

    /** With its token, « Renvoyer » puts the message back in the queue. */
    public function testAChiefResendsAMessageInErrorWithItsToken(): void
    {
        $this->makeCurrentAccountAChiefOfItsSection();
        $deliveryId = $this->aDeliveryInError();

        AuthSession::login($this->accountId, 'chief@test.com', 'chief');
        $response = $this->frontController('/mass-mail/deliveries/{id}/resend', 'resend', 'POST')
            ->handle(new \Tests\RequestWithInput(
                'POST',
                '/mass-mail/deliveries/' . $deliveryId . '/resend',
                [],
                [],
                [],
                [],
                (string) json_encode(['_csrf_token' => CsrfGuard::generateToken()])
            ));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(json_decode($response->getBody(), true)['success'] ?? false);
        $this->assertSame('pending', (new DeliveryRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->findById($deliveryId)?->status);
    }

    // -----------------------------------------------------------------
    // What a section chief may aim at
    // -----------------------------------------------------------------

    /**
     * A chief who is not a chef d'unité sends from their own section and
     * nowhere else. The select is locked, and a hidden field carries the
     * value — a disabled control is not submitted, so the lock alone
     * would post nothing at all.
     */
    /** #2124: with no record linked to the account, a new mailing starts from the Staff d'U. */
    public function testANewMailingOfAUnitChiefWithNoRecordStartsFromTheStaffDu(): void
    {
        $staffId = $this->createStaffDuSection();

        foreach (['superadmin', 'admin'] as $role) {
            AuthSession::login($this->accountId, 'chief@test.com', $role);
            $this->assertSame($staffId, $this->proposedSenderSection(), $role);
        }
    }

    public function testANewMailingOfAUnitChiefStartsFromTheSectionOfTheirRecord(): void
    {
        $this->createStaffDuSection();
        $this->makeCurrentAccountAChiefOfItsSection();

        foreach (['superadmin', 'admin'] as $role) {
            AuthSession::login($this->accountId, 'chief@test.com', $role);
            $this->assertSame($this->sectionId, $this->proposedSenderSection(), $role);
        }
    }

    private function createStaffDuSection(): int
    {
        $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)')
            ->execute(['STAFFDU', 'Staff', 50]);
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)')
            ->execute(['STAFFDU', $branchId, 'Staff']);

        return (int) $this->pdo->lastInsertId();
    }

    private function proposedSenderSection(): int
    {
        $body = (string) $this->controller->createForm($this->get('/mass-mail/new'), [])->getBody();
        $this->assertSame(1, preg_match('~<select[^>]*id="mm-section".*?</select>~s', $body, $select));
        $this->assertSame(1, preg_match('~<option value="(\d+)"[^>]*\sselected~', $select[0], $option));

        return (int) $option[1];
    }

    public function testASectionChiefGetsTheSenderSectionLockedAndStillPostsIt(): void
    {
        $this->makeCurrentAccountAChiefOfItsSection();
        $email = $this->createDraft('Verrou');
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $body = (string) $this->controller->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id])->getBody();

        $this->assertMatchesRegularExpression('~<select[^>]*id="mm-section"[^>]*disabled~', $body);
        $this->assertStringContainsString('<input type="hidden" name="section_id"', $body);
        $this->assertStringContainsString("seul un chef d&#039;unité peut en choisir une autre", $body);
    }

    /**
     * A list they may not target is rendered DISABLED, never dropped: a
     * draft created by a chef d'unité and reopened here must still say
     * which list it targets, and a select silently omitting the stored
     * value would save a different email than the one on screen. The
     * server re-checks every selection anyway (SECURITY.md §3).
     */
    public function testAListASectionChiefMayNotTargetIsShownDisabledRatherThanHidden(): void
    {
        $this->makeCurrentAccountAChiefOfItsSection();
        $email = $this->createDraft('Listes');
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $body = (string) $this->controller->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id])->getBody();

        // « Tous les membres actifs » is a chef d'unité's list.
        $this->assertMatchesRegularExpression(
            '~<option[^>]*value="default_active_members:"[^>]*disabled~',
            $body
        );
        // The mail merge is open to every chief — the file, not a section
        // list, names the recipients.
        $this->assertMatchesRegularExpression('~<option[^>]*value="mail_merge:"(?![^>]*disabled)~', $body);
    }

    public function testAnAdminSeesEveryListEnabled(): void
    {
        $email = $this->createDraft('Listes');

        $body = (string) $this->controller->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id])->getBody();

        $this->assertMatchesRegularExpression(
            '~<option[^>]*value="default_active_members:"(?![^>]*disabled)~',
            $body
        );
    }

    /**
     * Each custom list option says which kinds of blocks it holds, so the
     * page can say what the years change (chantier #729 §2.5): the years
     * apply to member groups only, contact groups are always included.
     * Every other list says « 0 » for both.
     */
    public function testEachCustomListOptionSaysWhichKindsOfGroupsItHolds(): void
    {
        $both = $this->customList('Staff élargi', member: true, contacts: true);
        $contactsOnly = $this->customList('Partenaires locaux', member: false, contacts: true);
        $membersOnly = $this->customList('Animateurs', member: true, contacts: false);
        $empty = $this->customList('Liste vide', member: false, contacts: false);

        $body = (string) $this->controller->createForm($this->get('/mass-mail/new'), [])->getBody();

        $cases = [[$both, '1', '1'], [$contactsOnly, '0', '1'], [$membersOnly, '1', '0'], [$empty, '0', '0']];
        foreach ($cases as [$listId, $members, $contacts]) {
            $this->assertMatchesRegularExpression(
                '~<option[^>]*value="custom:' . $listId . '"[^>]*data-member-groups="' . $members
                    . '"[^>]*data-contact-groups="' . $contacts . '"~',
                $body
            );
        }
        $this->assertMatchesRegularExpression(
            '~<option[^>]*value="default_active_members:"[^>]*data-member-groups="0"[^>]*data-contact-groups="0"~',
            $body
        );
        $this->assertMatchesRegularExpression(
            '~<option[^>]*value="mail_merge:"[^>]*data-member-groups="0"[^>]*data-contact-groups="0"~',
            $body
        );
    }

    /**
     * The sentence is right on the first paint, before any script runs:
     * a draft reopened on a list of contacts only says so at once.
     */
    public function testTheYearSentenceOfTheStoredCustomListIsRenderedByTheServer(): void
    {
        $contactsOnly = $this->customList('Partenaires locaux', member: false, contacts: true);
        $both = $this->customList('Staff élargi', member: true, contacts: true);
        $section = $this->createDraft('Section');

        $bodyOf = fn (Email $email): string => (string) $this->controller
            ->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id])
            ->getBody();

        $body = $bodyOf($this->createCustomDraft('Partenaires', $contactsOnly));
        $this->assertNoteShown('mm-custom-list-contacts-note', $body);
        $this->assertNoteHidden('mm-custom-list-mixed-note', $body);
        $this->assertStringContainsString("Cette liste ne contient que des contacts : l'année ne change rien.", $body);

        $body = $bodyOf($this->createCustomDraft('Staff', $both));
        $this->assertNoteShown('mm-custom-list-mixed-note', $body);
        $this->assertNoteHidden('mm-custom-list-contacts-note', $body);
        $this->assertMatchesRegularExpression(
            "~Les années choisies s'appliquent aux groupes de membres de cette liste\\. Ses groupes de contacts\\s+"
                . 'sont toujours inclus\\.~u',
            $body
        );

        $body = $bodyOf($section);
        $this->assertNoteHidden('mm-custom-list-mixed-note', $body);
        $this->assertNoteHidden('mm-custom-list-contacts-note', $body);
    }

    private function customList(string $name, bool $member, bool $contacts): int
    {
        $listId = $this->listService->createCustomList($name, 'Une liste de test.', null)->id;
        if ($member) {
            $this->listBlockService->createMemberGroup($listId, [], [$this->sectionId], [], null);
        }
        if ($contacts) {
            $this->blockRepository->create($listId, ListBlock::KIND_CONTACT_GROUP, 'Partenaires', null);
        }

        return $listId;
    }

    private function createCustomDraft(string $subject, int $listId): Email
    {
        return $this->massMailService->createDraft(
            $subject,
            '<p>Message</p>',
            $this->sectionId,
            Email::LIST_TYPE_CUSTOM,
            $listId,
            null,
            [$this->scoutYearId],
            $this->accountId,
            new SenderAuthorization(true, [], null),
            null
        );
    }

    private function assertNoteShown(string $id, string $body): void
    {
        $this->assertMatchesRegularExpression('~<p class="(?![^"]*d-none)[^"]*"\s+id="' . $id . '"~', $body);
    }

    private function assertNoteHidden(string $id, string $body): void
    {
        $this->assertMatchesRegularExpression('~<p class="[^"]*d-none[^"]*"\s+id="' . $id . '"~', $body);
    }

    // -----------------------------------------------------------------
    // Attachments
    // -----------------------------------------------------------------

    public function testDeletingAnAttachmentFromThePageRedirectsBackToIt(): void
    {
        $email = $this->createDraft('Pièces jointes');
        $this->pdo->exec("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, module_id, role_min) VALUES ('mass_mail/attachments/plan.pdf', 'plan.pdf', 'application/pdf', 10, 'mass_mail', 'chief')");
        $fileId = (int) $this->pdo->lastInsertId();
        $this->massMailService->addAttachment($email->id, $fileId);
        $attachmentId = $this->massMailService->getAttachments($email->id)[0]->id;

        $response = $this->controller->deleteAttachment(
            $this->post(['_csrf_token' => CsrfGuard::generateToken(), 'email_id' => (string) $email->id]),
            ['id' => (string) $attachmentId]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/mass-mail/' . $email->id, $response->getHeaders()['Location'] ?? null);
        $this->assertSame([], $this->massMailService->getAttachments($email->id));
    }

    // -----------------------------------------------------------------
    // RBAC, through the real Router + guard
    // -----------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function pageRouteProvider(): array
    {
        return [
            'composition' => ['/mass-mail/{id}', 'show'],
            'destinataires' => ['/mass-mail/{id}/recipients', 'recipients'],
            'création' => ['/mass-mail/new', 'createForm'],
        ];
    }

    /**
     * @dataProvider pageRouteProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pageRouteProvider')]
    public function testAChiefReachesTheEmailRoutes(string $path, string $action): void
    {
        $email = $this->createDraft('RBAC');
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $response = $this->frontController($path, $action)
            ->handle(new Request('GET', str_replace('{id}', (string) $email->id, $path), [], [], [], []));

        $this->assertNotSame(403, $response->getStatusCode());
    }

    /**
     * @dataProvider pageRouteProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pageRouteProvider')]
    public function testAnIntendantIsRefusedTheEmailRoutes(string $path, string $action): void
    {
        $email = $this->createDraft('RBAC');
        AuthSession::login($this->accountId, 'intendant@test.com', 'intendant');

        $response = $this->frontController($path, $action)
            ->handle(new Request('GET', str_replace('{id}', (string) $email->id, $path), [], [], [], []));

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * #218. `role_min: chief` opens these routes to every animateur of the
     * unit; only the SENDING section of a NEW draft was ever checked. An
     * existing draft of another section was therefore readable, editable,
     * movable to test and sendable by anybody who animates anything.
     */
    public function testASectionChiefCannotTouchADraftOfAnotherSection(): void
    {
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) SELECT 'LOU02', age_branch_id, 'Meute B' FROM sections WHERE id = {$this->sectionId}");
        $otherSectionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES ('x', 'blind-other-" . uniqid() . "')");
        $otherAccountId = (int) $this->pdo->lastInsertId();

        $email = $this->massMailService->createDraft(
            'Brouillon de la Meute B',
            '<p>Message</p>',
            $otherSectionId,
            Email::LIST_TYPE_DEFAULT_SECTION,
            null,
            $otherSectionId,
            [$this->scoutYearId],
            $otherAccountId,
            new SenderAuthorization(true, [], null),
            null
        );

        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        // Not 403: the same answer an unknown id gets, so the ids cannot be
        // walked to map the unit's mailings.
        $this->assertSame(404, $this->controller->show(
            $this->get('/mass-mail/' . $email->id),
            ['id' => (string) $email->id]
        )->getStatusCode());
        $this->assertSame(404, $this->controller->recipients(
            $this->get('/mass-mail/' . $email->id . '/recipients'),
            ['id' => (string) $email->id]
        )->getStatusCode());
        $this->assertSame(404, $this->controller->tracking(
            $this->get('/mass-mail/' . $email->id . '/tracking'),
            ['id' => (string) $email->id]
        )->getStatusCode());

        $status = $this->controller->changeStatus(
            $this->post([
                'action' => 'to_test',
                '_csrf_token' => CsrfGuard::generateToken(),
            ]),
            ['id' => (string) $email->id]
        );
        $this->assertSame(404, $status->getStatusCode());
        $this->assertSame(
            Email::STATUS_DRAFT,
            $this->massMailService->findById($email->id)?->status,
            "the state changed despite the refusal",
        );

        $saved = $this->controller->save(
            $this->post([
                'subject' => 'Réécrit',
                'body_html' => '<p>Réécrit</p>',
                'section_id' => (string) $otherSectionId,
                'list' => 'default_section:' . $otherSectionId,
                'scout_year_ids' => [(string) $this->scoutYearId],
                '_csrf_token' => CsrfGuard::generateToken(),
            ]),
            ['id' => (string) $email->id]
        );
        $this->assertSame(404, $saved->getStatusCode());
        $this->assertSame('Brouillon de la Meute B', $this->massMailService->findById($email->id)?->subject);

        $deleted = $this->controller->delete(
            $this->post(['_csrf_token' => CsrfGuard::generateToken()]),
            ['id' => (string) $email->id]
        );
        $this->assertSame(404, $deleted->getStatusCode());
        $this->assertNotNull($this->massMailService->findById($email->id), 'deleted by id despite being invisible');

        // And the list does not even name it.
        $this->assertStringNotContainsString(
            'Brouillon de la Meute B',
            (string) $this->controller->index($this->get('/mass-mail'), [])->getBody(),
        );
    }

    // -----------------------------------------------------------------
    // The author who left the section (issue #1262)
    //
    // The fixture's chief animates nothing: the account that wrote the draft
    // no longer animates the section it was written for.
    // -----------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function statusesOfAnUnsentEmail(): array
    {
        return ['a draft' => [Email::STATUS_DRAFT], 'an email moved to test' => [Email::STATUS_TEST]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statusesOfAnUnsentEmail')]
    public function testAnAuthorWhoLeftTheSectionLosesEveryActionOnItsUnsentEmail(string $status): void
    {
        $email = $this->createDraft('Brouillon de la Meute A');
        $this->pdo->prepare('UPDATE mass_mail_emails SET status = ? WHERE id = ?')->execute([$status, $email->id]);
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');
        $params = ['id' => (string) $email->id];
        $csrf = ['_csrf_token' => CsrfGuard::generateToken()];

        // Not 403: the answer an unknown id gets, so ids cannot be walked.
        $this->assertSame(404, $this->controller->show($this->get('/mass-mail/' . $email->id), $params)->getStatusCode());
        $this->assertSame(404, $this->controller->recipients($this->get('/x'), $params)->getStatusCode());
        $this->assertSame(404, $this->controller->recipientCount($this->get('/x'), $params)->getStatusCode());
        $this->assertSame(404, $this->controller->mergePreview($this->get('/x'), $params)->getStatusCode());
        $this->assertSame(404, $this->controller->tracking($this->get('/x'), $params)->getStatusCode());

        $this->assertSame(404, $this->controller->save($this->post([
            'subject' => 'Réécrit',
            'body_html' => '<p>Réécrit</p>',
            'section_id' => (string) $this->sectionId,
            'list' => 'default_section:' . $this->sectionId,
            'scout_year_ids' => [(string) $this->scoutYearId],
        ] + $csrf), $params)->getStatusCode());
        foreach (['to_test', 'to_draft', 'start_sending'] as $action) {
            $this->assertSame(
                404,
                $this->controller->changeStatus($this->post(['action' => $action] + $csrf), $params)->getStatusCode(),
                $action
            );
        }
        $this->assertSame(404, $this->controller->testSend($this->post(['to' => 'moi@example.test'] + $csrf), $params)->getStatusCode());
        $this->assertSame(404, $this->controller->delete($this->post($csrf), $params)->getStatusCode());

        $after = $this->massMailService->findById($email->id);
        $this->assertNotNull($after, 'deleted by its former author');
        $this->assertSame('Brouillon de la Meute A', $after->subject, 'rewritten by its former author');
        $this->assertSame($status, $after->status, 'moved or sent by its former author');
        $this->assertStringNotContainsString(
            'Brouillon de la Meute A',
            (string) $this->controller->index($this->get('/mass-mail'), [])->getBody(),
            'the list names a draft its author can no longer open'
        );
    }

    public function testAMailMergeDraftFollowsTheSameRule(): void
    {
        $audienceId = $this->audienceRepository->createAudience('camp.xlsx', 'Feuille1', ['Email', 'Prénom'], 1, $this->accountId);
        $this->audienceRepository->createRow($audienceId, 2, null, 'kaa@example.test', ['Email' => 'kaa@example.test', 'Prénom' => 'Kaa']);
        $email = $this->createMergeDraft('Publipostage de la Meute A', $audienceId);
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $this->assertSame(404, $this->controller->show(
            $this->get('/mass-mail/' . $email->id),
            ['id' => (string) $email->id]
        )->getStatusCode());
        $this->assertSame(404, $this->controller->delete(
            $this->post(['_csrf_token' => CsrfGuard::generateToken()]),
            ['id' => (string) $email->id]
        )->getStatusCode());
        $this->assertNotNull($this->massMailService->findById($email->id));
    }

    /**
     * What the author keeps is the history: reading what left, never acting
     * on it — not even « Renvoyer », which writes to the families.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('statusesOfAnEmailThatLeft')]
    public function testAnAuthorWhoLeftTheSectionStillReadsTheHistoryOfWhatItSent(string $status): void
    {
        $email = $this->createDraft('Envoyé depuis la Meute A');
        $this->pdo->prepare('UPDATE mass_mail_emails SET status = ? WHERE id = ?')->execute([$status, $email->id]);
        $deliveryId = (new DeliveryRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->create($email->id, 'x@example.test', 'error', 'Erreur');
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');
        $params = ['id' => (string) $email->id];
        $csrf = ['_csrf_token' => CsrfGuard::generateToken()];

        $this->assertSame(200, $this->controller->show($this->get('/mass-mail/' . $email->id), $params)->getStatusCode());
        $tracking = $this->controller->tracking($this->get('/x'), $params);
        $this->assertSame(200, $tracking->getStatusCode());
        $this->assertStringContainsString('x@example.test', (string) $tracking->getBody(), 'the history is there');
        $this->assertStringNotContainsString(
            'mmt-resend-btn',
            (string) $tracking->getBody(),
            'a « Renvoyer » button that the server would answer with a 404'
        );
        $this->assertSame(200, $this->controller->recipients($this->get('/x'), $params)->getStatusCode());
        $this->assertStringContainsString(
            'Envoyé depuis la Meute A',
            (string) $this->controller->index($this->get('/mass-mail'), [])->getBody()
        );

        $this->assertSame(404, $this->controller->delete($this->post($csrf), $params)->getStatusCode());
        $this->assertSame(404, $this->controller->changeStatus(
            $this->post(['action' => 'to_draft'] + $csrf),
            $params
        )->getStatusCode());
        $this->assertSame(404, $this->controller->save($this->post([
            'subject' => 'Réécrit', 'body_html' => '<p>x</p>', 'section_id' => (string) $this->sectionId,
            'list' => 'default_section:' . $this->sectionId, 'scout_year_ids' => [(string) $this->scoutYearId],
        ] + $csrf), $params)->getStatusCode());
        $resend = $this->controller->resend(
            new \Tests\RequestWithInput('POST', '/x', [], [], [], [], (string) json_encode($csrf)),
            ['id' => (string) $deliveryId]
        );
        $this->assertSame(404, $resend->getStatusCode());
        $this->assertSame(
            'error',
            (new DeliveryRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
                ->findById($deliveryId)?->status,
            'a message was sent again by a former author'
        );
        $this->assertSame('Envoyé depuis la Meute A', $this->massMailService->findById($email->id)?->subject);
    }

    /** @return array<string, array{string}> */
    public static function statusesOfAnEmailThatLeft(): array
    {
        return ['sent' => [Email::STATUS_SENT], 'being sent' => [Email::STATUS_SENDING]];
    }

    /** Someone else's sent mailing is not the author's history. */
    public function testASentEmailOfAnotherAuthorStaysInvisibleToAnAccountOutsideTheSection(): void
    {
        $this->pdo->exec("INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES ('x', 'blind-author-" . uniqid() . "')");
        $otherAccountId = (int) $this->pdo->lastInsertId();
        $email = $this->massMailService->createDraft(
            'Envoi de quelqu\'un d\'autre',
            '<p>Message</p>',
            $this->sectionId,
            Email::LIST_TYPE_DEFAULT_SECTION,
            null,
            $this->sectionId,
            [$this->scoutYearId],
            $otherAccountId,
            new SenderAuthorization(true, [], null),
            null
        );
        $this->pdo->exec("UPDATE mass_mail_emails SET status = 'sent' WHERE id = {$email->id}");
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $this->assertSame(404, $this->controller->show(
            $this->get('/mass-mail/' . $email->id),
            ['id' => (string) $email->id]
        )->getStatusCode());
    }

    /**
     * The other half of the rule: the section's CURRENT animateurs and the
     * chef d'unité take the draft over, whoever wrote it.
     */
    public function testTheCurrentAnimateursOfTheSectionAndTheUnitChiefTakeTheDraftOver(): void
    {
        $this->pdo->exec("INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES ('x', 'blind-former-" . uniqid() . "')");
        $formerAuthorId = (int) $this->pdo->lastInsertId();
        $email = $this->massMailService->createDraft(
            'Brouillon repris',
            '<p>Message</p>',
            $this->sectionId,
            Email::LIST_TYPE_DEFAULT_SECTION,
            null,
            $this->sectionId,
            [$this->scoutYearId],
            $formerAuthorId,
            new SenderAuthorization(true, [], null),
            null
        );
        $params = ['id' => (string) $email->id];

        $this->makeCurrentAccountAChiefOfItsSection();
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');
        $this->assertSame(200, $this->controller->show($this->get('/mass-mail/' . $email->id), $params)->getStatusCode());
        $saved = $this->controller->save($this->post([
            'subject' => 'Brouillon repris et réécrit', 'body_html' => '<p>x</p>',
            'section_id' => (string) $this->sectionId, 'list' => 'default_section:' . $this->sectionId,
            'scout_year_ids' => [(string) $this->scoutYearId], '_csrf_token' => CsrfGuard::generateToken(),
        ]), $params);
        $this->assertSame(302, $saved->getStatusCode());
        $this->assertSame('Brouillon repris et réécrit', $this->massMailService->findById($email->id)?->subject);

        AuthSession::login($this->accountId, 'admin@test.com', 'admin');
        $this->assertSame(200, $this->controller->show($this->get('/mass-mail/' . $email->id), $params)->getStatusCode());
    }

    /** The other side of the tracking page's button: whoever may resend is offered it. */
    public function testACurrentAnimateurOfTheSectionIsOfferedTheResendButton(): void
    {
        $email = $this->createDraft('Suivi');
        $this->pdo->exec("UPDATE mass_mail_emails SET status = 'sent' WHERE id = {$email->id}");
        (new DeliveryRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->create($email->id, 'x@example.test', 'error', 'Erreur');
        $this->makeCurrentAccountAChiefOfItsSection();
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $tracking = $this->controller->tracking($this->get('/x'), ['id' => (string) $email->id]);

        $this->assertSame(200, $tracking->getStatusCode());
        $this->assertStringContainsString('mmt-resend-btn', (string) $tracking->getBody());
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function frontController(string $path, string $action, string $method = 'GET'): FrontController
    {
        $router = new Router();
        $router->addRoute($method, $path, MassMailController::class, $action, 'chief');

        $configFile = sys_get_temp_dir() . '/test_mass_mail_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));
        $frontController->registerController(MassMailController::class, $this->controller);

        return $frontController;
    }

    private function createDraft(string $subject): Email
    {
        return $this->massMailService->createDraft(
            $subject,
            '<p>Message</p>',
            $this->sectionId,
            Email::LIST_TYPE_DEFAULT_SECTION,
            null,
            $this->sectionId,
            [$this->scoutYearId],
            $this->accountId,
            new SenderAuthorization(true, [], null),
            null
        );
    }

    private function createMergeDraft(string $subject, int $audienceId): Email
    {
        return $this->massMailService->createDraft(
            $subject,
            '<p>Bonjour {{Prénom}}</p>',
            $this->sectionId,
            Email::LIST_TYPE_MAIL_MERGE,
            null,
            null,
            [],
            $this->accountId,
            new SenderAuthorization(true, [], null),
            $audienceId
        );
    }

    /** Issue #2035: the two refusals over HTTP — another account's file, and a year not offered. */
    public function testAnotherAccountsFileAndAnUnofferedYearAreRefusedOverHttp(): void
    {
        $audienceId = $this->audienceRepository->createAudience('camp.xlsx', 'Feuille1', ['Email'], 1, $this->accountId);
        $this->audienceRepository->createRow($audienceId, 2, null, 'kaa@example.test', ['Email' => 'kaa@example.test']);
        $email = $this->createMergeDraft('Publipostage', $audienceId);
        $otherId = (new \Core\Security\UserAccountRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        ))->create('autre@test.com')->id;
        $this->pdo->prepare('UPDATE mass_mail_audiences SET created_by = ? WHERE id = ?')
            ->execute([$otherId, $audienceId]);
        $this->makeCurrentAccountAChiefOfItsSection();
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');
        $params = ['id' => (string) $email->id];

        $preview = $this->controller->mergePreview($this->get('/x'), $params);
        $this->assertSame(422, $preview->getStatusCode());
        $this->assertStringNotContainsString('kaa@example.test', (string) $preview->getBody());

        $this->massMailService->moveToTest($email->id, null);
        $this->controller->testSend(
            $this->post(['_csrf_token' => CsrfGuard::generateToken(), 'to' => 'chief@test.com']),
            $params
        );
        $this->assertStringContainsString("importée par quelqu'un d'autre", (string) json_encode(
            $_SESSION,
            JSON_UNESCAPED_UNICODE
        ));
    }

    public function testAYearNotOfferedIsRefusedOverHttp(): void
    {
        $email = $this->createDraft('Année');
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 0)')
            ->execute(['2001-2002', '2001-09-01', '2002-08-31']);
        $oldYearId = (int) $this->pdo->lastInsertId();
        $this->makeCurrentAccountAChiefOfItsSection();
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $response = $this->controller->save($this->post([
            '_csrf_token' => CsrfGuard::generateToken(),
            'subject' => 'Année',
            'body_html' => '<p>Corps</p>',
            'section_id' => (string) $email->sectionId,
            'list' => 'default_section:' . $email->sectionId,
            'scout_year_ids' => [(string) $oldYearId],
        ]), ['id' => (string) $email->id]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('années scoutes proposées', (string) $response->getBody());
    }

    private function get(string $path): Request
    {
        return new Request('GET', $path, [], [], [], []);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(array $body): Request
    {
        return new Request('POST', '/mass-mail', [], $body, [], []);
    }


    // -----------------------------------------------------------------
    // What a chief sees when it FAILS (issue #449)
    //
    // Twelve of this controller's catch bodies had never been executed by
    // the suite. Three of them turned out never to have been reachable at
    // all, and that is the first half of this section: they name
    // MassMailException while the call inside them raises
    // MailingListException, a SIBLING class (both \RuntimeException +
    // Core\Exception\UserFacingException, neither one's parent). The
    // failure they were written for therefore walked past them into a 500.
    //
    // The scenario is an ordinary one and needs no doubles: the « external »
    // list is contributed by the registration module (ARCHITECTURE.md
    // §7.5), and MailingListService's own docblock says the provider is
    // null « whenever that module is disabled ». An email written while it
    // was enabled still points at that list afterwards. The harness here
    // builds MailingListService without a provider, which IS that state.
    // -----------------------------------------------------------------

    public function testTheRecipientsPageStillOpensWhenItsListCannotBeResolved(): void
    {
        $email = $this->createExternalListDraft('Invitation aux inscriptions');

        $response = $this->controller->recipients(
            $this->get('/mass-mail/' . $email->id . '/recipients'),
            ['id' => (string) $email->id]
        );

        // Before the fix this threw MailingListException out of the
        // controller: the page a chief clicks to check who a mail is going
        // to answered a 500.
        $this->assertSame(200, $response->getStatusCode());
        // Asserted on the REASON, not on the breadcrumb: « Destinataires » is
        // passed unconditionally on the only path that renders a 200, so an
        // assertion on it cannot fail and says nothing (chantier §1). The
        // count section itself renders empty for a null estimate — the
        // template's `{% elseif estimate %}` chain has no `{% else %}` — so
        // the flash is the only thing that tells the chief why.
        $this->assertStringContainsString(
            'Liste externe indisponible',
            (string) $response->getBody(),
            'the page opened without telling the chief why it shows no count'
        );
    }

    public function testTheRecipientCountSaysWhyRatherThanCrashing(): void
    {
        $email = $this->createExternalListDraft('Invitation aux inscriptions');

        $response = $this->controller->recipientCount(
            $this->get('/mass-mail/' . $email->id . '/recipient-count'),
            ['id' => (string) $email->id]
        );

        $this->assertSame(404, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($payload);
        $this->assertFalse($payload['success']);
        // The service's own words, carried through. Asserted on the PAYLOAD,
        // and the distinction matters: the browser does not show them.
        // `recipientSentence()` in public/assets/js/mass-mail-compose.js
        // returns '' on `!data.success` and never reads `data.error`, which
        // tests/js/mass-mail-compose.test.js already pins. So the confirm
        // dialog looks the same before and after this fix, and what changed
        // is server-side: a clean 404 where an uncaught MailingListException
        // used to become a 500. Surfacing the reason in the dialog is #579.
        $this->assertSame('Liste externe indisponible.', $payload['error']);
    }

    public function testLaunchingASendIsRefusedWhenItsListCannotBeResolved(): void
    {
        $email = $this->createExternalListDraft('Invitation aux inscriptions');
        $this->massMailService->moveToTest($email->id, $this->accountId);

        $response = $this->controller->changeStatus(
            $this->post(['action' => 'start_sending', '_csrf_token' => CsrfGuard::generateToken()]),
            ['id' => (string) $email->id]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Liste externe indisponible.', FlashMessage::get()['message'] ?? null);
        // The state matters more than the message: the freeze must not have
        // half-happened, and the email must still be re-sendable once the
        // module is back.
        $this->assertSame(Email::STATUS_TEST, $this->massMailService->findById($email->id)?->status);
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_deliveries')->fetchColumn(),
            'the freeze wrote recipients despite refusing the send'
        );
    }

    public function testAnUnknownStatusActionIsRefusedAndChangesNothing(): void
    {
        $email = $this->createDraft('Fête de section');

        $response = $this->controller->changeStatus(
            $this->post(['action' => 'to_the_moon', '_csrf_token' => CsrfGuard::generateToken()]),
            ['id' => (string) $email->id]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Action inconnue.', FlashMessage::get()['message'] ?? null);
        $this->assertSame(Email::STATUS_DRAFT, $this->massMailService->findById($email->id)?->status);
    }

    // -----------------------------------------------------------------
    // A mail merge whose audience the viewer may not read
    //
    // NOT a purged audience, and the distinction cost this section a
    // rewrite. A real purge goes through AudienceRepository::deleteById(),
    // whose FIRST statement sets mass_mail_emails.audience_id to NULL —
    // matching the schema's own `ON DELETE SET NULL` and the comment beside
    // it («  the sent email itself lives on, merely unlinked »). So a purge
    // never leaves an email pointing at an audience that is gone, and the
    // branch below is gated on exactly that pointer being non-null.
    //
    // The first version of these tests raw-DELETEd the audience row, which
    // the SQLite test schema permits because it declares the foreign key
    // without an action. That fabricated a state production cannot reach —
    // which is the very defect issue #449 is about, reintroduced in the
    // tests written to close it. A reviewer caught it.
    //
    // The reachable half is the other one the branch's own comment names:
    // « a purged OR SOMEONE ELSE'S audience ». A unit chief prepares a mail
    // merge for a section with the file they imported; a chief of that
    // section opens « Destinataires ». The audience is there, and not
    // theirs to read.
    // -----------------------------------------------------------------

    public function testAnAudienceImportedBySomebodyElseIsReportedOnTheRecipientsPage(): void
    {
        $email = $this->createMergeDraftOwnedBySomebodyElse('Convocation');
        $this->makeCurrentAccountAChiefOfItsSection();
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $response = $this->controller->recipients(
            $this->get('/mass-mail/' . $email->id . '/recipients'),
            ['id' => (string) $email->id]
        );

        $this->assertSame(200, $response->getStatusCode());
        // Asserted on the rendered page rather than on FlashMessage::get():
        // the base template DISPLAYS the flash, which consumes it, so by the
        // time a test could read it the page has already shown it. Reading
        // the body is also the stronger question — whether the chief sees
        // it, not whether something was set.
        // The fragment deliberately carries NO apostrophe: Twig escapes « ' »
        // to « &#039; », so asserting the service's « quelqu'un d'autre »
        // verbatim fails against a page that does show it.
        $this->assertStringContainsString(
            'réimportez votre propre fichier',
            (string) $response->getBody(),
            'the page opened without telling the chief why it shows no audience'
        );
    }

    public function testTheComposerOffersTheImportZoneAgainForAnAudienceNotYours(): void
    {
        $email = $this->createMergeDraftOwnedBySomebodyElse('Convocation');
        $this->makeCurrentAccountAChiefOfItsSection();
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $response = $this->controller->show($this->get('/mass-mail/' . $email->id), ['id' => (string) $email->id]);

        // Not an error page: the composer simply has no audience to show,
        // which is what the branch's own comment says it is for.
        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();

        // The import zone is OFFERED — compose.html.twig hangs `d-none` on
        // that div when an audience is present, so an empty class attribute
        // is the zone being shown. Asserting the draft's own subject instead
        // would prove nothing: it is rendered whatever the audience state.
        $this->assertStringContainsString('<div class="" id="mm-merge-upload-state">', $body);

        // And nothing of the other account's file leaks into the page:
        // `buildComposeContext()` swallows the refusal, and a swallow that
        // kept the audience would show a filename, a row count and the
        // column names of a file this chief may not read.
        //
        // The two assertions are NOT independent, and saying so is more use
        // than implying two guards: a kept audience both prints the filename
        // AND hangs `d-none` on the zone above, so the first assertion is
        // the one that fires. Measured — mutating the swallow to keep the
        // audience fails on the zone, not here. This line stays because it
        // names what must not appear, which the class attribute does not.
        $this->assertStringNotContainsString('invites.xlsx', $body, 'the other account\'s file leaked');
    }

    public function testAnUnknownAudienceIsNotFound(): void
    {
        $response = $this->controller->showAudience($this->get('/mass-mail/audiences/999'), ['id' => '999']);

        $this->assertSame(404, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($payload);
        $this->assertFalse($payload['success']);
        $this->assertStringContainsString('introuvable', (string) $payload['error']);
    }

    public function testAMergePreviewOnAnEmailThatIsNotAMergeIsRefused(): void
    {
        $email = $this->createDraft('Fête de section');

        $response = $this->controller->mergePreview(
            $this->get('/mass-mail/' . $email->id . '/merge-preview'),
            ['id' => (string) $email->id]
        );

        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($payload);
        $this->assertSame("Cet email n'est pas un publipostage.", $payload['error']);
    }

    // -----------------------------------------------------------------
    // Attachments, once the email has left the draft
    // -----------------------------------------------------------------

    public function testAnAttachmentCannotBeAddedOnceTheEmailLeftDraft(): void
    {
        $email = $this->createDraft('Fête de section');
        $this->massMailService->moveToTest($email->id, $this->accountId);

        $_FILES['file'] = $this->uploadablePdf();
        $stored = self::storedAttachments();
        $response = $this->controller->uploadAttachment(
            $this->post(['_csrf_token' => CsrfGuard::generateToken()]),
            ['id' => (string) $email->id]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString(
            'brouillon',
            (string) (FlashMessage::get()['message'] ?? '')
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_attachments')->fetchColumn()
        );
        // And nothing was uploaded (issue #578): the email's state is asked
        // before UploadHandler runs, so no `files` row is inserted and no
        // bytes land in storage. Checked only after the upload, the refusal
        // used to leave both behind, for an email that no screen would ever
        // attach them to.
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn(),
            'the upload survived the refusal'
        );
        $this->assertSame($stored, self::storedAttachments(), 'the refused file was written to storage');
    }

    /**
     * What the page's UploadHandler has stored under mass_mail/attachments.
     * Compared before and after rather than expected empty: the storage
     * root is the system temporary directory, shared with other tests.
     *
     * @return list<string>
     */
    private static function storedAttachments(): array
    {
        return glob(sys_get_temp_dir() . '/mass_mail/attachments/*') ?: [];
    }

    public function testAnAttachmentCannotBeRemovedOnceTheEmailLeftDraft(): void
    {
        $email = $this->createDraft('Fête de section');
        $attachmentId = $this->attachPdf($email->id);
        $this->massMailService->moveToTest($email->id, $this->accountId);

        $response = $this->controller->deleteAttachment(
            $this->post([
                'email_id' => (string) $email->id,
                '_csrf_token' => CsrfGuard::generateToken(),
            ]),
            ['id' => (string) $attachmentId]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString(
            'brouillon',
            (string) (FlashMessage::get()['message'] ?? '')
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_attachments')->fetchColumn(),
            'the attachment went away despite the refusal'
        );
    }

    // -----------------------------------------------------------------
    // Helpers for the failure paths above
    // -----------------------------------------------------------------

    /**
     * An email on the « external » list — the one the registration module
     * contributes. Nothing here configures a provider, which is exactly
     * the state MailingListService documents for that module being
     * disabled, and creation does not require one.
     */
    private function createExternalListDraft(string $subject): Email
    {
        return $this->massMailService->createDraft(
            $subject,
            '<p>Message</p>',
            $this->sectionId,
            Email::LIST_TYPE_EXTERNAL,
            null,
            null,
            [$this->scoutYearId],
            $this->accountId,
            new SenderAuthorization(true, [], null),
            null
        );
    }

    /**
     * A mail merge belonging to another account, with the audience that
     * account imported — the legitimate state a unit chief leaves behind
     * after preparing a section's mail merge.
     */
    private function createMergeDraftOwnedBySomebodyElse(string $subject): Email
    {
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['x', 'blind-importer-' . uniqid()]);
        $otherAccountId = (int) $this->pdo->lastInsertId();

        $audienceId = $this->audienceRepository->createAudience(
            'invites.xlsx',
            'Feuille1',
            ['Prénom', 'Email'],
            1,
            $otherAccountId
        );

        return $this->massMailService->createDraft(
            $subject,
            '<p>Bonjour {{Prénom}}</p>',
            $this->sectionId,
            Email::LIST_TYPE_MAIL_MERGE,
            null,
            null,
            [],
            $otherAccountId,
            new SenderAuthorization(true, [], null),
            $audienceId
        );
    }

    /**
     * Makes the signed-in account a chief OF THE EMAIL'S SECTION, which is
     * how a non-unit-chief reaches an email to act on it at all: Controller\
     * MassMailController admits one through allowedListSectionIds (and, to
     * READ the history of a mailing it sent, as its creator — never to act,
     * issue #1262). Those ids come from MassMailAccessService::
     * getUserSectionIds() — a linked member with a function carrying that
     * section's desk code. Built here rather than asserted, because without
     * it the page under test answers 404 and the branch is never reached.
     */
    private function makeCurrentAccountAChiefOfItsSection(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $blindIndex = $encryption->blindIndex(
            EncryptionService::normalizeEmailForIndex('chief@test.com'),
            'email'
        );

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK-CHIEF-1')");
        $memberId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO member_years
                (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                 email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->scoutYearId,
            // Each column has its OWN encryption context, and a mismatch
            // surfaces as « Decryption failed » from deep inside
            // MemberProfileRepository rather than as a wrong value.
            $encryption->encrypt('Chef', 'member_years.first_name'),
            $encryption->encrypt('Exemple', 'member_years.last_name'),
            $encryption->encrypt('chief@test.com', 'member_years.email'),
            $blindIndex,
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec(
            "INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('Animateur', 'Animateur', 'chief', 1)"
        );
        $functionId = (int) $this->pdo->lastInsertId();

        $sectionCode = (string) $this->pdo->query(
            'SELECT desk_code FROM sections WHERE id = ' . $this->sectionId
        )->fetchColumn();
        self::assertSame('LOU01', $sectionCode, 'the fixture no longer matches the section it targets');

        $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function)
             VALUES (?, ?, ?, 1)'
        )->execute([$memberYearId, $functionId, $this->sectionId]);
    }

    /**
     * A real PDF on disk, in the shape PHP hands an upload over. Real
     * because UploadHandler reads the file with finfo and refuses anything
     * whose bytes do not match the allowed types — a fabricated array with
     * type: application/pdf would be refused for the wrong reason and prove
     * nothing about the branch under test.
     *
     * @return array{name: string, tmp_name: string, error: int, size: int, type: string}
     */
    private function uploadablePdf(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'mm_attach_') ?: sys_get_temp_dir() . '/mm_attach';
        file_put_contents(
            $path,
            "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
            . "2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
        );

        return [
            'name' => 'programme.pdf',
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($path),
            'type' => 'application/pdf',
        ];
    }

    /**
     * Attaches a PDF through the controller's own success path, so the
     * refusal tested afterwards is refusing something that really exists.
     */
    private function attachPdf(int $emailId): int
    {
        $_FILES['file'] = $this->uploadablePdf();
        $response = $this->controller->uploadAttachment(
            $this->post(['_csrf_token' => CsrfGuard::generateToken()]),
            ['id' => (string) $emailId]
        );
        $_FILES = [];
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            'Pièce jointe ajoutée.',
            FlashMessage::get()['message'] ?? null,
            'the fixture could not attach anything, so the refusal below would prove nothing'
        );

        $stmt = $this->pdo->prepare('SELECT id FROM mass_mail_attachments WHERE email_id = ?');
        $stmt->execute([$emailId]);
        $id = $stmt->fetchColumn();
        // fetchColumn() answers false with no row, and (int) false is 0 — an
        // id no attachment has. Asserted rather than cast, so a fixture that
        // silently attached nothing fails here instead of making the refusal
        // test below refuse something that never existed.
        self::assertIsNumeric($id, 'no attachment row was created for this email');

        return (int) $id;
    }


    // -----------------------------------------------------------------
    // A spreadsheet the importer refuses
    // -----------------------------------------------------------------

    /**
     * The import contract is all-or-nothing and says so
     * (`AudienceImportService`: « Validation is all-or-nothing: any error
     * refuses the WHOLE file, and the AudienceImportException lists every
     * offending line at once »). Both halves are asserted here, because
     * the interesting failure is the one that refuses the file and keeps
     * half of it.
     */
    public function testARefusedSpreadsheetIsReportedLineByLineAndStoresNothing(): void
    {
        $path = $this->xlsxWithTwoBadAddresses();

        // getFile() reads $_FILES, so the upload is placed there rather
        // than in the Request — the same route PHP itself uses.
        $_FILES['file'] = [
            'name' => 'invites.xlsx',
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($path),
            'type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
        $response = $this->controller->importAudience(
            new Request('POST', '/mass-mail/audiences', [], [
                '_csrf_token' => CsrfGuard::generateToken(),
            ], [], []),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($payload);
        $this->assertFalse($payload['success']);
        // Every offending line at once, not the first one: a chief fixing
        // a file one error per upload is the failure this contract exists
        // to prevent.
        $this->assertCount(2, $payload['errors']);
        $this->assertStringContainsString('Ligne 2', (string) $payload['errors'][0]);
        $this->assertStringContainsString('Ligne 4', (string) $payload['errors'][1]);

        // Nothing stored — neither the audience nor the good rows.
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_audiences')->fetchColumn()
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_audience_rows')->fetchColumn()
        );
    }

    /**
     * A genuine .xlsx — written with the library that reads it — holding
     * two rows the importer must refuse and one it would accept.
     */
    private function xlsxWithTwoBadAddresses(): string
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['Prénom', 'Email'],
            ['Alice', 'pas-une-adresse'],
            ['Bob', 'bob@test.be'],
            ['Chloé', 'chloe@@test.be'],
        ], null, 'A1');

        $path = tempnam(sys_get_temp_dir(), 'mm_audience_') ?: sys_get_temp_dir() . '/mm_audience';
        $path .= '.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);

        return $path;
    }


    // -----------------------------------------------------------------
    // Issue #1105 — an animateur of one section is not staff of another
    // because a child sharing their Desk address is an animé there.
    // -----------------------------------------------------------------

    /**
     * The scenario of #1105: the signed-in account animates the Pionniers
     * (PIO01); a child sharing its Desk address is an animé of the
     * Louveteaux ($this->sectionId). Returns the Pionniers' section id.
     *
     * @param string $childRole the child's function role in the Louveteaux:
     *        an animé's, or a real animateur's for the positive case
     */
    private function parentAnimateurWithAChildIn(string $childRole): int
    {
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$this->sectionId}")
            ->fetchColumn();
        $this->pdo->exec(
            "INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('PIO01', {$branchId}, 'Poste')"
        );
        $pionniers = (int) $this->pdo->lastInsertId();

        $this->linkedMemberOfCurrentAccount('PARENT', $pionniers, 'chief');
        $this->linkedMemberOfCurrentAccount('CHILD', $this->sectionId, $childRole);
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        return $pionniers;
    }

    private function linkedMemberOfCurrentAccount(string $deskId, int $sectionId, string $role): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years
                (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                 email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->scoutYearId,
            $encryption->encrypt($deskId, 'member_years.first_name'),
            $encryption->encrypt('Famille', 'member_years.last_name'),
            $encryption->encrypt('chief@test.com', 'member_years.email'),
            $encryption->blindIndex(EncryptionService::normalizeEmailForIndex('chief@test.com'), 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO functions (desk_code, label, role, confirmed) VALUES (?, ?, ?, 1)')
            ->execute(['F-' . $deskId, 'Fonction ' . $deskId, $role]);
        $functionId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function)
             VALUES (?, ?, ?, 1)'
        )->execute([$memberYearId, $functionId, $sectionId]);
    }

    /** A Louveteaux draft written by another account, to the Louveteaux' families. */
    private function louveteauxDraftOfSomebodyElse(): Email
    {
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['x', 'blind-lou-staff-' . uniqid()]);

        return $this->massMailService->createDraft(
            'Réunion des Louveteaux',
            '<p>Bonjour</p>',
            $this->sectionId,
            Email::LIST_TYPE_DEFAULT_SECTION,
            null,
            $this->sectionId,
            [$this->scoutYearId],
            (int) $this->pdo->lastInsertId(),
            new SenderAuthorization(true, [], null),
            null
        );
    }

    public function testAChildAniméDoesNotOpenItsSectionListToTheParent(): void
    {
        $pionniers = $this->parentAnimateurWithAChildIn('identified');

        $composer = (string) $this->controller->createForm($this->get('/mass-mail/new'), [])->getBody();
        self::assertSame(
            1,
            preg_match('~value="default_section:' . $pionniers . '"(?![^>]*disabled)~', $composer),
            "the parent's own section list is not offered, so the check below proves nothing"
        );
        self::assertSame(
            0,
            preg_match('~value="default_section:' . $this->sectionId . '"(?![^>]*disabled)~', $composer),
            'the Louveteaux list is offered to a parent who only has a child there'
        );

        $forged = $this->controller->create(
            $this->post([
                '_csrf_token' => CsrfGuard::generateToken(),
                'section_id' => (string) $pionniers,
                'list' => 'default_section:' . $this->sectionId,
                'scout_year_ids' => [(string) $this->scoutYearId],
                'subject' => 'À toutes les familles',
                'body_html' => '<p>Message</p>',
            ]),
            []
        );

        self::assertSame(422, $forged->getStatusCode(), 'a forged Louveteaux list was accepted');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_emails')->fetchColumn());
    }

    public function testAChildAniméDoesNotOpenItsSectionsMailingsToTheParent(): void
    {
        $draft = $this->louveteauxDraftOfSomebodyElse();
        $this->parentAnimateurWithAChildIn('identified');
        $id = ['id' => (string) $draft->id];
        $csrf = CsrfGuard::generateToken();

        $answers = [
            'show' => $this->controller->show($this->get('/mass-mail/' . $draft->id), $id),
            'recipients' => $this->controller->recipients($this->get('/mass-mail/' . $draft->id . '/recipients'), $id),
            'tracking' => $this->controller->tracking($this->get('/mass-mail/' . $draft->id . '/tracking'), $id),
            'save' => $this->controller->save($this->post([
                '_csrf_token' => $csrf,
                'section_id' => (string) $this->sectionId,
                'list' => 'default_section:' . $this->sectionId,
                'scout_year_ids' => [(string) $this->scoutYearId],
                'subject' => 'Réécrit',
                'body_html' => '<p>Réécrit</p>',
            ]), $id),
            'to_test' => $this->controller->changeStatus(
                $this->post(['_csrf_token' => $csrf, 'action' => 'to_test']),
                $id
            ),
            'delete' => $this->controller->delete($this->post(['_csrf_token' => $csrf]), $id),
        ];

        self::assertSame(
            array_fill_keys(array_keys($answers), 404),
            array_map(static fn($response): int => $response->getStatusCode(), $answers)
        );
        // Refused before anything was written (#387).
        $after = $this->massMailService->findById($draft->id);
        self::assertSame(['Réunion des Louveteaux', Email::STATUS_DRAFT], [$after?->subject, $after?->status]);
    }

    public function testAParentWhoReallyAnimatesBothSectionsKeepsBoth(): void
    {
        $draft = $this->louveteauxDraftOfSomebodyElse();
        $this->parentAnimateurWithAChildIn('chief');

        $response = $this->controller->show($this->get('/mass-mail/' . $draft->id), ['id' => (string) $draft->id]);

        self::assertSame(200, $response->getStatusCode());
    }


    // -----------------------------------------------------------------
    // An email imported from a former site (data_migration, lot C, D11)
    // -----------------------------------------------------------------

    /**
     * Written through mass_mail's own import interface and nothing of the
     * data_migration module — the state of a site that disabled it after
     * its migration. The keys are this harness's (setUp()).
     *
     * @return array{email_id: int, accepted: int, unknown: int, attachment: int}
     */
    private function importedEmail(): array
    {
        $this->pdo->prepare(
            "INSERT INTO sections (desk_code, age_branch_id, name) SELECT 'STAFFDU', age_branch_id, 'Staff d''U' "
                . 'FROM sections WHERE id = ?'
        )->execute([$this->sectionId]);
        $pdf = \Tests\Modules\MassMail\ImportedEmailFixture::pdf();
        try {
            $emailId = \Tests\Modules\MassMail\ImportedEmailFixture::service($this->pdo, sys_get_temp_dir())->import(
                \Tests\Modules\MassMail\ImportedEmailFixture::email(
                    'c-page',
                    null,
                    [],
                    [new \Modules\MassMail\Api\ImportedAttachment($pdf, 'programme.pdf')]
                )
            )->emailId;
        } finally {
            @unlink($pdf);
        }
        $ids = [];
        $delivery = $this->pdo->prepare('SELECT id FROM mass_mail_deliveries WHERE email_id = ? AND status = ?');
        foreach (['sent' => 'accepted', 'unknown' => 'unknown'] as $status => $key) {
            $delivery->execute([$emailId, $status]);
            $ids[$key] = (int) $delivery->fetchColumn();
            $delivery->closeCursor();
        }
        $attachment = $this->pdo->prepare('SELECT id FROM mass_mail_attachments WHERE email_id = ?');
        $attachment->execute([$emailId]);

        return [
            'email_id' => $emailId,
            'accepted' => $ids['accepted'],
            'unknown' => $ids['unknown'],
            'attachment' => (int) $attachment->fetchColumn(),
        ];
    }

    public function testAnImportedEmailPageIsReadOnlyWithItsBannerAndOriginalSender(): void
    {
        $imported = $this->importedEmail();

        $body = (string) $this->controller->show(
            $this->get('/mass-mail/' . $imported['email_id']),
            ['id' => (string) $imported['email_id']]
        )->getBody();

        $this->assertStringContainsString('Élément historique en lecture seule', $body);
        $this->assertStringContainsString('>Importé<', $body);
        $this->assertStringContainsString('Éclaireurs 99e Exempleville &lt;eclaireurs@exemple.test&gt;', $body);
        $this->assertStringContainsString('« Parents des Éclaireurs » (nom d&#039;origine)', $body);
        $this->assertStringContainsString('programme.pdf', $body);
        // Nothing to act with: no form posting to the email, no status
        // button, no attachment control.
        $this->assertStringNotContainsString('id="mm-compose-form"', $body);
        $this->assertStringNotContainsString('/status"', $body);
        $this->assertStringNotContainsString('/attachments"', $body);
        $this->assertStringNotContainsString('mass-mail-compose.js', $body);
    }

    public function testTheListBadgesAnImportedEmailWithItsSenderAndList(): void
    {
        $this->importedEmail();

        $body = (string) $this->controller->index($this->get('/mass-mail'), [])->getBody();

        $this->assertStringContainsString('>Importé<', $body);
        $this->assertStringContainsString('De : Éclaireurs 99e Exempleville &lt;eclaireurs@exemple.test&gt;', $body);
        $this->assertStringContainsString('Liste « Parents des Éclaireurs » (nom d\'origine)', $body);
        $this->assertStringNotContainsString('/delete"', $body);
    }

    public function testTheTrackingOfAnImportedEmailShowsTheOriginalStatusesAndNoResend(): void
    {
        $imported = $this->importedEmail();

        $body = (string) $this->controller->tracking(
            $this->get('/mass-mail/' . $imported['email_id'] . '/tracking'),
            ['id' => (string) $imported['email_id']]
        )->getBody();

        $this->assertStringContainsString('Élément historique en lecture seule', $body);
        $this->assertStringContainsString('Accepté par le serveur d&#039;envoi', $body);
        $this->assertStringContainsString('>Inconnu<', $body);
        $this->assertStringNotContainsString('Remis', $body);
        $this->assertStringNotContainsString('mmt-resend-btn', $body);
        $this->assertStringNotContainsString('Renvoyer', $body);
    }

    public function testTheRecipientsPageOfAnImportedEmailRecomputesNothing(): void
    {
        $imported = $this->importedEmail();
        // The recount is observed, not inferred from the page: a flash it
        // set would already be consumed by the render, and one that
        // succeeded would change nothing visible.
        $guarded = new class (...$this->massMailServiceArguments) extends MassMailService {
            public function estimateRecipientCount(int $id): array
            {
                throw new \LogicException('estimateRecipientCount() ran for an imported email.');
            }
        };
        $controller = clone $this->controller;
        (new \ReflectionProperty(MassMailController::class, 'massMailService'))->setValue($controller, $guarded);

        $response = $controller->recipients(
            $this->get('/mass-mail/' . $imported['email_id'] . '/recipients'),
            ['id' => (string) $imported['email_id']]
        );

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('ses destinataires ne sont pas recalculés', $body);
        $this->assertStringContainsString('« Parents des Éclaireurs » (nom d&#039;origine)', $body);
    }

    public function testResendingAMessageOfAnImportedEmailIsRefusedByTheServer(): void
    {
        $imported = $this->importedEmail();

        foreach ([$imported['accepted'], $imported['unknown']] as $deliveryId) {
            $request = new \Tests\RequestWithInput(
                'POST',
                '/mass-mail/deliveries/' . $deliveryId . '/resend',
                [],
                [],
                [],
                [],
                (string) json_encode(['_csrf_token' => CsrfGuard::generateToken()])
            );
            $response = $this->controller->resend($request, ['id' => (string) $deliveryId]);

            $this->assertSame(422, $response->getStatusCode());
            $refusal = json_decode((string) $response->getBody(), true);
            $this->assertStringContainsString('importé de l', (string) ($refusal['error'] ?? ''));
        }
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM mass_mail_deliveries WHERE status = 'pending'")->fetchColumn()
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn());
    }

    public function testSavingDeletingAndTheAttachmentsOfAnImportedEmailAreRefused(): void
    {
        $imported = $this->importedEmail();
        $id = (string) $imported['email_id'];

        $save = $this->controller->save($this->post([
            '_csrf_token' => CsrfGuard::generateToken(),
            'section_id' => (string) $this->sectionId,
            'list' => 'default_section:' . $this->sectionId,
            'scout_year_ids' => [(string) $this->scoutYearId],
            'subject' => 'Réécrit',
            'body_html' => '<p>Réécrit</p>',
        ]), ['id' => $id]);
        $this->assertSame(422, $save->getStatusCode());

        $this->controller->delete($this->post(['_csrf_token' => CsrfGuard::generateToken()]), ['id' => $id]);
        $this->assertStringContainsString('importé de l', (string) (FlashMessage::get()['message'] ?? ''));

        $_FILES['file'] = $this->uploadablePdf();
        $this->controller->uploadAttachment($this->post(['_csrf_token' => CsrfGuard::generateToken()]), ['id' => $id]);
        $this->assertStringContainsString('importé de l', (string) (FlashMessage::get()['message'] ?? ''));

        $this->controller->deleteAttachment(
            $this->post(['_csrf_token' => CsrfGuard::generateToken(), 'email_id' => $id]),
            ['id' => (string) $imported['attachment']]
        );
        $this->assertStringContainsString('importé de l', (string) (FlashMessage::get()['message'] ?? ''));

        $this->controller->changeStatus(
            $this->post(['_csrf_token' => CsrfGuard::generateToken(), 'action' => 'start_sending']),
            ['id' => $id]
        );
        $this->assertStringContainsString('importé de l', (string) (FlashMessage::get()['message'] ?? ''));

        $email = $this->massMailService->findById($imported['email_id']);
        $this->assertSame("Infos camp d'été 2024", $email?->subject);
        $this->assertSame(Email::STATUS_SENT, $email?->status);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM mass_mail_attachments WHERE email_id = {$id}")->fetchColumn()
        );
    }

    /**
     * Every route the lot changed, on an imported email, through the real
     * Router and guard at the `role_min` module.json declares for it.
     *
     * @return array<string, array{string, string, string}> method, path, action
     */
    public static function importedEmailRouteProvider(): array
    {
        $wanted = [
            'show',
            'save',
            'recipients',
            'delete',
            'uploadAttachment',
            'deleteAttachment',
            'tracking',
            'resend',
            'index',
        ];
        $manifest = \Core\Module\ModuleManifest::fromFile(dirname(__DIR__, 4) . '/modules/mass_mail/module.json');
        $cases = [];
        foreach ($manifest->routes as $route) {
            if (str_ends_with($route['controller'], 'MassMailController')
                && in_array($route['action'], $wanted, true)
            ) {
                $cases["{$route['method']} {$route['path']}"] = [$route['method'], $route['path'], $route['action']];
            }
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('importedEmailRouteProvider')]
    public function testAChiefPassesTheGuardOfTheImportedEmailRoutes(string $method, string $path, string $action): void
    {
        $this->assertSame('chief', $this->declaredRoleMin($method, $path));
        $response = $this->routeOnImported($method, $path, $action, 'chief');

        $this->assertNotSame(403, $response->getStatusCode(), "{$method} {$path}");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('importedEmailRouteProvider')]
    public function testAnIntendantIsRefusedTheImportedEmailRoutes(string $method, string $path, string $action): void
    {
        $response = $this->routeOnImported($method, $path, $action, 'intendant');

        $this->assertSame(403, $response->getStatusCode(), "{$method} {$path}");
    }

    private function declaredRoleMin(string $method, string $path): string
    {
        $manifest = \Core\Module\ModuleManifest::fromFile(dirname(__DIR__, 4) . '/modules/mass_mail/module.json');
        foreach ($manifest->routes as $route) {
            if ($route['method'] === $method && $route['path'] === $path) {
                return $route['role_min'];
            }
        }

        return '';
    }

    private function routeOnImported(string $method, string $path, string $action, string $role): \Core\Http\Response
    {
        $imported = $this->importedEmail();
        $id = match ($action) {
            'deleteAttachment' => $imported['attachment'],
            'resend' => $imported['accepted'],
            default => $imported['email_id'],
        };
        AuthSession::login($this->accountId, $role . '@test.com', $role);

        $router = new Router();
        $router->addRoute($method, $path, MassMailController::class, $action, $this->declaredRoleMin($method, $path));
        $configFile = sys_get_temp_dir() . '/test_mass_mail_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));
        $frontController->registerController(MassMailController::class, $this->controller);

        return $frontController->handle(new \Tests\RequestWithInput(
            $method,
            str_replace('{id}', (string) $id, $path),
            [],
            ['_csrf_token' => CsrfGuard::generateToken(), 'email_id' => (string) $imported['email_id']],
            [],
            [],
            (string) json_encode(['_csrf_token' => CsrfGuard::generateToken()])
        ));
    }

    /** Issue #2144: a double tap is one draft; a refused one is corrected and sent again. */
    public function testTheSameSendTwiceIsOneDraftAndLeadsToIt(): void
    {
        $token = \Core\Creation\CreationToken::draw();
        $send = fn (string $subject): \Core\Http\Response => $this->controller->create($this->post([
            '_csrf_token' => CsrfGuard::generateToken(),
            'creation_token' => $token,
            'section_id' => (string) $this->sectionId,
            'list' => 'default_section:' . $this->sectionId,
            'scout_year_ids' => [(string) $this->scoutYearId],
            'subject' => $subject,
            'body_html' => '<p>Bienvenue.</p>',
        ]), []);

        $this->assertSame(422, $send('')->getStatusCode());
        $first = $send('Première réunion');
        $second = $send('Première réunion');

        $id = (int) $this->pdo->query('SELECT MIN(id) FROM mass_mail_emails')->fetchColumn();
        $this->assertSame('/mass-mail/' . $id, $first->getHeaders()['Location'] ?? null);
        $this->assertSame('/mass-mail/' . $id, $second->getHeaders()['Location'] ?? null);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_emails')->fetchColumn());
    }

    /** The draft is there, then its journal entry breaks the page: trying again leads to that draft. */
    public function testAFailureAfterTheDraftExistsNeverMakesASecondOne(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER broken_journal BEFORE INSERT ON event_log
             WHEN NEW.event_type = 'email_created' BEGIN SELECT RAISE(ABORT, 'broken'); END"
        );
        $request = $this->post([
            '_csrf_token' => CsrfGuard::generateToken(),
            'creation_token' => \Core\Creation\CreationToken::draw(),
            'section_id' => (string) $this->sectionId,
            'list' => 'default_section:' . $this->sectionId,
            'scout_year_ids' => [(string) $this->scoutYearId],
            'subject' => 'Première réunion',
            'body_html' => '<p>Bienvenue.</p>',
        ]);

        try {
            $this->controller->create($request, []);
            $this->fail('the failure must reach the caller');
        } catch (\PDOException) {
        }
        $id = (int) $this->pdo->query('SELECT MIN(id) FROM mass_mail_emails')->fetchColumn();
        $again = $this->controller->create($request, []);

        $this->assertSame('/mass-mail/' . $id, $again->getHeaders()['Location'] ?? null);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_emails')->fetchColumn());
    }
}
