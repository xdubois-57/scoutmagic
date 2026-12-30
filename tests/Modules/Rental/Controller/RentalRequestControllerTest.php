<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Controller;

use Tests\Core\Mail\Template\EmailTemplateRendererFactory;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\HumanCheck\HumanCheckService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\TwigFactory;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Availability\BookingConstraints;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Controller\RentalRequestController;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAssetManagerRepository;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalConditionsVersionRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Document\StandardTemplates;
use Modules\Rental\Service\RentalBookingService;
use Modules\Rental\Service\RentalConditionsService;
use Modules\Rental\Service\RentalManagerService;
use Modules\Rental\Service\RentalPricingService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;

/**
 * The two public surfaces of a booking, end to end through the real
 * controller: the request form and the renter's tracking page.
 *
 * Tests\Modules\Rental\Service\RentalBookingServiceTest already covers what
 * the service decides — references, encryption, hold expiry, occupancy. What
 * only a controller test can prove is the part a service never sees: that
 * HumanCheck and CSRF actually gate the form, that availability is re-checked
 * server-side rather than trusted from the submitted fields, that the two
 * tick-boxes are enforced where they are read, that the tracking token is the
 * *only* thing standing between a stranger and a renter's identity, and that
 * the managers' notification carries none of it.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalRequestControllerTest extends TestCase
{
    /** Where a request leads whoever has not proven its address (#2024). */
    private const SENT = '/locations/local-saint-georges/demande/envoyee';

    private \PDO $pdo;
    private Environment $twig;
    private RentalRequestController $controller;
    private RentalAssetRepository $assetRepository;
    private RentalAssetManagerRepository $managerRepository;
    private RentalBookingRepository $bookingRepository;
    private \Modules\Rental\Repository\RentalBookingCommentRepository $commentRepository;
    private \Modules\Rental\Service\RentalOperationsService $operationsService;
    private RentalConstraintsRepository $constraintsRepository;
    private RentalPricingService $pricingService;
    private EditableContentService $editableContentService;
    private RentalConditionsService $conditionsService;
    private EncryptionService $encryption;
    private SettingService $settingService;
    private int $scoutYearId;

    /** @var list<array{to: string, subject: string, html: string, text: string, headers: array<string, string>}> */
    private array $sentMail = [];

    /** The address whose mail the transport refuses, when a test needs one to. */
    private ?string $refusedRecipient = null;

    /** @var list<array{typeId: string, recipients: array<int, array{userAccountId: int, memberId: ?int}>, payload: array<string, mixed>}> */
    private array $notifications = [];

    /** @var list<int> the Staff d'U member ids the fallback finds */
    private array $unitStaff = [];

    private string $storagePath;
    private \Modules\Rental\Service\RentalDocumentService $documentService;
    private \Modules\Rental\Service\RentalSignedContractService $signedContractService;
    private \Modules\Rental\Service\RentalModificationService $modificationService;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        // Kept on the instance because one test raises the human-check
        // threshold for itself (see testABotSubmittingInstantlyIsRefused).
        // It must be THIS object: SettingService caches per instance and
        // clears its own cache on write, so a second one would update the
        // database while the controller went on reading the old value.
        $this->settingService = $settingService = new SettingService(new SettingRepository($this->pdo));
        // One second: the shortest delay that still makes the "submitted
        // instantly" barrier real, and the test suite pays it once per
        // submission.
        $settingService->register('human_check_min_delay_seconds', '1', 'number', 'Délai minimum', 'Description de test.');
        $settingService->register('human_check_form_validity_seconds', '600', 'number', 'Validité', 'Description de test.');
        $settingService->register('base_url', 'https://unite.test', 'text', 'URL', 'Description de test.');
        $settingService->register('site_name', 'Unité Test', 'text', 'Nom', 'Description de test.');

        $scoutYearService = new ScoutYearService($this->pdo);
        // Derived, never hardcoded: the controller resolves the year from
        // today's date, and a hardcoded label would put the test's managers
        // in a different year from the one the code looks in.
        $this->scoutYearId = $scoutYearService->getCurrentYear()['id'];

        $connection = Connection::withPdo($this->pdo);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $this->assetRepository = new RentalAssetRepository($this->pdo, $this->encryption);
        $this->managerRepository = new RentalAssetManagerRepository($this->pdo);
        $this->bookingRepository = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->constraintsRepository = new RentalConstraintsRepository($this->pdo);
        $this->editableContentService = new EditableContentService(new EditableContentRepository($this->pdo));
        $this->conditionsService = new RentalConditionsService(
            new RentalConditionsVersionRepository($this->pdo),
            $this->editableContentService
        );

        $memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository($connection, $this->encryption)
);
        $bookingService = new RentalBookingService($this->bookingRepository, $journalService);

        $availabilityService = new RentalAvailabilityService(
            new AvailabilityCalculator(),
            $this->constraintsRepository,
            // The booking service is its own occupancy source — the same
            // wiring public/index.php does, so a submission genuinely blocks
            // the next one here rather than only in production.
            [$bookingService]
        );
        $this->pricingService = new RentalPricingService(
            new RentalPricingRepository($this->pdo),
            new RentalPricingEngine(),
            $journalService
        );

        $this->commentRepository = new \Modules\Rental\Repository\RentalBookingCommentRepository(
            $this->pdo,
            $this->encryption
        );
        $this->operationsService = new \Modules\Rental\Service\RentalOperationsService(
            $this->bookingRepository,
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            $this->commentRepository,
            new \Modules\Rental\Repository\RentalModificationRepository($this->pdo),
            $availabilityService,
            $this->pricingService,
            $journalService
        );

        $this->twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['rental' => dirname(__DIR__, 4) . '/modules/rental/views', 'inbound_mail' => dirname(__DIR__, 4) . '/modules/inbound_mail/views']
        );
        $this->twig->addGlobal('site_name', 'Unité Test');
        $this->twig->addGlobal('is_authenticated', false);
        $this->twig->addGlobal('current_user_role', 'public');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('current_path', '/locations');
        $this->twig->addGlobal('csp_nonce', 'test-nonce');

        $mailService = new RentalBookingMailService(
            $this->recordingMailService(),
            EmailTemplateRendererFactory::shippedOnlyForModule($this->twig, 'rental'),
            $settingService,
            $journalService,
            // « Et maintenant ? », in the e-mails and on the tracking page
            // alike (#708, IT-15).
            journey: new \Modules\Rental\Service\RentalJourneyService($this->bookingRepository),
            // The booking's log of e-mails, sent or failed, as in production
            // — what says an acknowledgement did not leave (issue #2076).
            sentEmails: new \Modules\Rental\Repository\RentalSentEmailRepository($this->pdo, $this->encryption)
        );

        // The contract's two signatures (#708, IT-16): real files, under a
        // storage directory of this test's own.
        $this->storagePath = sys_get_temp_dir() . '/rental_tracking_' . bin2hex(random_bytes(6));
        mkdir($this->storagePath . '/rental/documents', 0755, true);
        $fileRepository = new \Core\File\FileRepository($this->pdo);
        $documentRepository = new \Modules\Rental\Repository\RentalDocumentRepository($this->pdo);
        $this->documentService = new \Modules\Rental\Service\RentalDocumentService(
            $documentRepository,
            $this->bookingRepository,
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            $this->editableContentService,
            $fileRepository,
            new \Core\File\EncryptedFileStorageService($fileRepository, $this->encryption, $this->storagePath),
            new \Core\File\AttachedFileRemover($fileRepository, $this->storagePath),
            new \Core\Pdf\DocumentPdfService(),
            new \Core\Security\HtmlSanitizer(),
            $settingService,
            $journalService,
            $this->storagePath
        );
        // As public/index.php wires it (#927, chantier §2.3): the tracking
        // page shows the replacement contract of a modification in progress.
        $occupancyGuard = new \Modules\Rental\Service\RentalOccupancyGuard(
            $this->bookingRepository,
            $availabilityService,
            $this->pricingService
        );
        $this->modificationService = new \Modules\Rental\Service\RentalModificationService(
            $this->bookingRepository,
            new \Modules\Rental\Repository\RentalModificationRepository($this->pdo),
            $documentRepository,
            $occupancyGuard,
            $availabilityService,
            $this->pricingService,
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            $journalService,
            $this->documentService,
            null,
            $mailService
        );
        $this->signedContractService = new \Modules\Rental\Service\RentalSignedContractService(
            $this->documentService,
            $documentRepository,
            new \Core\Signature\PersonalSignatureService(
                new \Core\Signature\PersonalSignatureRepository($this->pdo, $this->encryption),
                $journalService
            ),
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            $mailService,
            new \Core\Pdf\PdfCompressor($this->storagePath . '/temp'),
            $journalService,
            null,
            null,
            null,
            $occupancyGuard,
            $this->modificationService
        );

        $this->controller = new RentalRequestController(
            $this->twig,
            $this->assetRepository,
            $bookingService,
            $availabilityService,
            $this->pricingService,
            $mailService,
            new RentalManagerService($this->managerRepository, $memberService, $journalService),
            $scoutYearService,
            new HumanCheckService(
                $this->encryption,
                new HumanCheckRateLimitRepository($this->pdo),
                $settingService,
                $journalService
            ),
            $settingService,
            $this->operationsService,
            $this->conditionsService,
            // §6.32: the renter's own ICS feed. Both handles are nullable
            // and null without the `calendar` module — only the generator
            // is borrowed, no calendar row is ever involved.
            new \Modules\Calendar\Service\IcsBuilder(),
            new \Modules\Rental\Calendar\RenterFeedBuilder('https://unite.test'),
            // « Nouvelle demande de location » (#708, IT-05), recorded.
            $this->recordingNotificationService(),
            new \Modules\Rental\Service\ManagerRecipientResolver(
                $this->managerRepository,
                new \Core\Member\MemberAccountResolver(
                    new \Core\Import\MemberYearRepository($this->pdo),
                    new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption),
                    new \Core\Security\UserAccountRepository($this->pdo, $this->encryption)
                ),
                $journalService,
                fn(): array => $this->unitStaff
            ),
            $this->signedContractService,
            $this->documentService,
            \Tests\Support\EncryptingUploads::handler($fileRepository, $this->storagePath),
            // A contract the booking has outgrown is voided (#708, IT-20).
            new \Modules\Rental\Service\RentalContractValidityService(
                $this->documentService,
                new \Modules\Rental\Repository\RentalDocumentRepository($this->pdo),
                $this->bookingRepository,
                \Tests\Modules\Rental\RentalTestHelper::bookingAudit($this->pdo, $this->encryption)
            ),
            journalService: $journalService,
            // The privacy policy in force, archived on read (chantier RGPD, IT-06).
            privacyPolicy: $this->privacyPolicy(),
            // One send, one request (#2217), as public/index.php wires it.
            creations: new \Core\Creation\CreationGuard(new \Core\Creation\CreationClaimRepository($this->pdo)),
            sentEmails: new \Modules\Rental\Repository\RentalSentEmailRepository($this->pdo, $this->encryption)
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
        $_POST = [];
        $this->sentMail = [];
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_SESSION = [];
        $_POST = [];
        $_FILES = [];

        foreach (glob($this->storagePath . '/rental/documents/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storagePath . '/rental/documents');
        @rmdir($this->storagePath . '/rental');
        @rmdir($this->storagePath);
    }

    /**
     * A MailService that records instead of sending. Recording rather than
     * expecting a call count is deliberate: several tests need to read what
     * went out — above all to assert what is *not* in it.
     */
    private function recordingMailService(): MailService
    {
        $mock = $this->createStub(MailService::class);
        $mock->method('send')->willReturnCallback(
            function (
                string $to,
                string $subject,
                string $bodyHtml,
                string $bodyText,
                ?string $replyTo = null,
                array $attachments = [],
                ?string $fromAddressOverride = null,
                ?string $fromNameOverride = null,
                array $extraHeaders = []
            ): void {
                if ($to === $this->refusedRecipient) {
                    throw new \Core\Mail\MailException('Every transport refused the message.');
                }
                $this->sentMail[] = [
                    'to' => $to,
                    'subject' => $subject,
                    'html' => $bodyHtml,
                    'text' => $bodyText,
                    'headers' => $extraHeaders,
                ];
            }
        );

        return $mock;
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function createAsset(bool $isPublic = true, ?int $capacity = null): int
    {
        $assetId = $this->assetRepository->create(
            'Local',
            'Local Saint-Georges',
            'local-saint-georges',
            $capacity,
            1,
            null,
            null,
            '+32 470 00 00 00',
            $isPublic
        );
        $this->pricingService->saveAssetPricing($assetId, 'per_night', 12000, null, null);

        if ($capacity !== null) {
            $this->constraintsRepository->save($assetId, new BookingConstraints(maxPersons: $capacity));
        }

        return $assetId;
    }

    private function recordingNotificationService(): \Core\Notification\NotificationService
    {
        $service = $this->createStub(\Core\Notification\NotificationService::class);
        $service->method('dispatch')->willReturnCallback(
            function (string $typeId, array $recipients, array $payload): void {
                $this->notifications[] = ['typeId' => $typeId, 'recipients' => $recipients, 'payload' => $payload];
            }
        );

        return $service;
    }

    /** An account for this address, so a notification can reach it. */
    private function addAccount(string $email): int
    {
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute([
                $this->encryption->encrypt($email, 'user_accounts.email'),
                $this->encryption->blindIndex(strtolower($email), 'email'),
            ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function addManager(int $assetId, string $email, bool $isRenterContact = false): int
    {
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-' . strtoupper(substr(md5($email), 0, 8)));
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, $email);
        $this->managerRepository->grant($assetId, $memberId, $isRenterContact);

        return $memberId;
    }

    private function arrival(int $daysAhead = 30): string
    {
        return (new \DateTimeImmutable('today'))->modify('+' . $daysAhead . ' days')->format('Y-m-d');
    }

    private function departure(int $daysAhead = 33): string
    {
        return $this->arrival($daysAhead);
    }

    /**
     * The HumanCheck fields a real browser would submit, harvested from the
     * form the controller actually rendered.
     *
     * @return array<string, string>
     */
    private function humanCheckFields(string $formBody): array
    {
        preg_match('/name="human_check_token" value="([^"]+)"/', $formBody, $tokenMatch);
        preg_match('/class="hc-trap"[^>]*>\s*<label[^>]*>[^<]*<\/label>\s*<input[^>]*id="([^"]+)"/', $formBody, $trapMatch);

        $this->assertNotEmpty($tokenMatch, 'The request form must carry a human_check_token for an anonymous visitor');
        $this->assertNotEmpty($trapMatch, 'The request form must carry the honeypot field');

        return ['human_check_token' => $tokenMatch[1], $trapMatch[1] => ''];
    }

    private function conditionsVersionIn(string $formBody): string
    {
        preg_match('/name="conditions_version" value="([0-9a-f]{12})"/', $formBody, $match);
        $this->assertNotEmpty($match, 'The request form must carry the version of the conditions it shows');

        return $match[1];
    }

    private function renderForm(): string
    {
        $response = $this->controller->form(
            new Request('GET', '/locations/local-saint-georges/demande', [], [], [], []),
            ['slug' => 'local-saint-georges']
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
    }

    /**
     * A complete, valid submission.
     *
     * The HumanCheck challenge is harvested from the form the controller
     * really rendered, and the minimum delay is waited out *after* that —
     * the barrier measures time since the challenge was issued, so sleeping
     * before harvesting would prove nothing.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function validBody(array $overrides = [], bool $withHumanCheck = true, bool $waitForDelay = true): array
    {
        $body = [
            '_csrf_token' => CsrfGuard::generateToken(),
            'arrival' => $this->arrival(),
            'departure' => $this->departure(),
            'persons' => '20',
            'units' => '1',
            'category' => '',
            'name' => 'Jeanne Martin',
            'email' => 'jeanne.martin@example.be',
            'phone' => '+32 495 11 22 33',
            'organisation' => 'Les Scouts de Nulle Part',
            'purpose' => 'Week-end de section',
            'comment' => 'Nous arriverons vers 18h.',
            // Asked on the form since #1944: the address and the country
            // are required, the rest optional and left blank here.
            'billing_address' => 'Rue des Tilleuls 12, 1300 Wavre',
            'billing_country' => 'BE',
            'accept_conditions' => '1',
            'accept_privacy' => '1',
        ];

        // Harvested from the form like the HumanCheck fields: the version a
        // browser submits is the one it was shown (issue #494).
        $form = $this->renderForm();
        $body['conditions_version'] = $this->conditionsVersionIn($form);

        if ($withHumanCheck) {
            $body += $this->humanCheckFields($form);
            if ($waitForDelay) {
                sleep(1);
            }
        }

        return array_merge($body, $overrides);
    }

    /**
     * @param array<string, string> $body
     */
    private function submit(array $body): \Core\Http\Response
    {
        // CsrfGuard::validateRequest() reads the superglobal directly, as it
        // does behind a real POST.
        $_POST = $body;

        return $this->controller->submit(
            new Request('POST', '/locations/local-saint-georges/demande', [], $body, [], ['REMOTE_ADDR' => '203.0.113.7']),
            ['slug' => 'local-saint-georges']
        );
    }

    private function bookingCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM rental_bookings')->fetchColumn();
    }

    /** Issue #2151: a request prices every item asked for, per item and day. */
    #[\PHPUnit\Framework\Attributes\TestWith(['1', 1])]
    #[\PHPUnit\Framework\Attributes\TestWith(['3', 3])]
    public function testARequestIsPricedForTheQuantityAsked(string $units, int $items): void
    {
        $assetId = $this->createAsset();
        $this->pdo->prepare('UPDATE rental_assets SET quantity = ?')->execute([8]);
        $this->pricingService->saveAssetPricing($assetId, 'per_room_day', 4000, null, null);

        $this->assertSame(302, $this->submit($this->validBody(['units' => $units]))->getStatusCode());

        $select = $this->pdo->prepare('SELECT id FROM rental_bookings');
        $select->execute();
        $id = (int) $select->fetchColumn();
        $booking = $this->bookingRepository->findById($id) ?? self::fail('no booking');
        $line = $booking->effectivePrice()?->lines[0] ?? self::fail('no price');
        $days = 1 + (int) (new \DateTimeImmutable($booking->arrivalDate))
            ->diff(new \DateTimeImmutable($booking->departureDate))->days;
        $this->assertSame($items * $days, $line->quantity);
        $this->assertSame($items . ($items > 1 ? ' pièces' : ' pièce'), explode(' × ', $line->label)[0]);
        $this->assertSame(4000 * $line->quantity, $booking->effectiveTotalCents());
    }

    // ── The form itself ─────────────────────────────────────────────────

    public function testTheFormIsReachableByAnAnonymousVisitor(): void
    {
        $this->createAsset();

        $this->assertStringContainsString('Envoyer ma demande', $this->renderForm());
    }

    public function testANonPublicAssetHasNoRequestFormAtAll(): void
    {
        // A 404, never a 403: "this exists but is not for you" is itself a
        // disclosure about the unit's assets.
        $this->createAsset(isPublic: false);

        $response = $this->controller->form(
            new Request('GET', '/locations/local-saint-georges/demande', [], [], [], []),
            ['slug' => 'local-saint-georges']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAnUnknownSlugIsA404(): void
    {
        $response = $this->controller->form(
            new Request('GET', '/locations/inexistant/demande', [], [], [], []),
            ['slug' => 'inexistant']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testANonPublicAssetRefusesASubmissionToo(): void
    {
        // The guard is on the action, not only on the page that links to it.
        $this->createAsset(isPublic: false);

        $this->assertSame(404, $this->submit([
            '_csrf_token' => CsrfGuard::generateToken(),
            'arrival' => $this->arrival(),
            'departure' => $this->departure(),
            'name' => 'Jeanne',
            'email' => 'jeanne@example.be',
        ])->getStatusCode());
        $this->assertSame(0, $this->bookingCount());
    }

    // ── CSRF ────────────────────────────────────────────────────────────

    public function testASubmissionWithoutAValidCsrfTokenIsRefused(): void
    {
        $this->createAsset();
        $body = $this->validBody();
        $body['_csrf_token'] = 'forged';

        $this->assertSame(302, $this->submit($body)->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
        $this->assertSame(0, $this->bookingCount());
    }

    // ── HumanCheck ──────────────────────────────────────────────────────

    public function testAHumanSubmittingAfterTheDelayIsAccepted(): void
    {
        $this->createAsset();
        $body = $this->validBody();


        $response = $this->submit($body);

        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, $this->bookingCount());
    }

    public function testABotFillingTheHoneypotIsRefusedAndNoBookingIsStored(): void
    {
        $this->createAsset();
        $body = $this->validBody();
        $trapField = array_key_last($body);
        $body[$trapField] = 'http://spam.example';

        $response = $this->submit($body);

        $this->assertSame(0, $this->bookingCount());
        // The form comes back with the visitor's input, never a dead-end
        // error page — and the message never says which barrier tripped.
        $this->assertStringContainsString('Envoyer ma demande', (string) $response->getBody());
        $this->assertStringNotContainsString('honeypot', strtolower((string) $response->getBody()));
    }

    public function testABotSubmittingInstantlyIsRefused(): void
    {
        $this->createAsset();

        // A threshold no rounding can reach, and no wait at all.
        //
        // HumanCheckService measures `time() - $timestamp` in WHOLE
        // seconds, so against the suite's ordinary one-second threshold a
        // render at X.999 and a submission at X+1.001 elapse "one second"
        // without anybody having waited — and this test then admits the
        // bot it exists to refuse. Not hypothetical: it failed on CI
        // exactly that way, on a pull request that touched no PHP at all.
        //
        // Ten seconds cannot be crossed by a boundary, and costs nothing
        // here because this is the one test that deliberately does NOT
        // wait. The other submissions keep the one-second threshold the
        // suite pays for on every one of them.
        $this->settingService->setInternal('human_check_min_delay_seconds', '10');

        // Submitted the same instant the challenge was rendered, under the
        // minimum delay.
        $this->submit($this->validBody(waitForDelay: false));

        $this->assertSame(0, $this->bookingCount());
    }

    public function testAnIdentifiedVisitorSkipsHumanCheckEntirely(): void
    {
        // A logged-in member filling the form for an outside group must not
        // be made to wait two seconds, and the partial renders nothing for
        // them — so there is no token to submit either.
        $this->createAsset();
        AuthSession::login(1, 'chief@test.be', 'chief');
        $this->twig->addGlobal('is_authenticated', true);

        $response = $this->submit($this->validBody(withHumanCheck: false));

        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, $this->bookingCount());
    }

    // ── Server-side validation ──────────────────────────────────────────

    public function testAMalformedDateIsRefused(): void
    {
        $this->createAsset();

        $response = $this->submit($this->validBody(['arrival' => '31/12/2027']));

        $this->assertSame(0, $this->bookingCount());
        $this->assertStringContainsString('Les dates ne sont pas valides.', (string) $response->getBody());
    }

    public function testACapacityOverrunIsRefusedEvenThoughTheFormNeverOfferedIt(): void
    {
        // The number of people is re-checked against the asset's own limit
        // server-side: a hand-crafted POST must not book 400 people into a
        // hall for 40.
        $this->createAsset(capacity: 40);

        $response = $this->submit($this->validBody(['persons' => '400']));

        $this->assertSame(0, $this->bookingCount());
        $this->assertStringContainsString('40', (string) $response->getBody());
    }

    /** #1538: a head count or a quantity beyond any bound is refused before the price is computed. */
    public function testAnUnboundedHeadCountOrQuantityIsRefusedAndStoresNothing(): void
    {
        $this->createAsset();

        $persons = $this->submit($this->validBody(['persons' => '99999999999999999999']));
        $units = $this->submit($this->validBody(['units' => '0']));

        $this->assertSame(0, $this->bookingCount());
        $this->assertStringContainsString(
            'Le nombre de participants doit être compris entre 0 et 9999.',
            (string) $persons->getBody()
        );
        $this->assertStringContainsString(
            'La quantité demandée doit être un nombre entier',
            html_entity_decode((string) $units->getBody(), ENT_QUOTES)
        );
    }

    /** #1538: a stay longer than the asset accepts is refused at submission too. */
    public function testASubmittedStayOfCenturiesIsRefused(): void
    {
        $this->createAsset();

        $response = $this->submit($this->validBody(['departure' => '9999-12-31']));

        $this->assertSame(0, $this->bookingCount());
        $this->assertStringContainsString('La durée maximum est de', (string) $response->getBody());
    }

    public function testDatesAlreadyTakenAreRefusedOnTheSecondSubmission(): void
    {
        // The whole point of registering the booking service as an occupancy
        // provider: the calendar the second visitor saw may be minutes old.
        $this->createAsset();

        $this->assertSame(302, $this->submit($this->validBody())->getStatusCode());
        $response = $this->submit($this->validBody(['email' => 'second@example.be']));

        $this->assertSame(1, $this->bookingCount());
        $this->assertStringContainsString('alert-danger', (string) $response->getBody());
    }

    // ── One send, one request (#2217) ───────────────────────────────────

    public function testADoubleSendIsOneRequestAnsweredTwiceAlike(): void
    {
        $assetId = $this->createAsset();
        $this->addManager($assetId, 'manager@unite.test');
        $this->addAccount('manager@unite.test');
        $body = $this->validBody(['creation_token' => \Core\Creation\CreationToken::draw()]);

        $first = $this->submit($body);
        $mails = count($this->sentMail);
        // The second request read the session before the first wrote to it.
        unset($_SESSION['_rental_request_receipt']);
        $second = $this->submit($body);

        $this->assertSame(self::SENT, $first->getHeaders()['Location'] ?? null);
        $this->assertSame(self::SENT, $second->getHeaders()['Location'] ?? null);
        $this->assertSame(1, $this->bookingCount());
        $this->assertSame(1, $mails);
        $this->assertCount(1, $this->sentMail);
        $this->assertCount(1, $this->notifications);
        $receipt = \Modules\Rental\Booking\RequestReceipt::read($assetId) ?? self::fail('no receipt');
        $this->assertSame('jeanne.martin@example.be', $receipt['email']);
        $this->assertTrue($receipt['acknowledged']);
    }

    public function testASecondSendSaysTheAcknowledgementDidNotLeaveWhenTheFirstFailed(): void
    {
        $assetId = $this->createAsset();
        $this->refusedRecipient = 'jeanne.martin@example.be';
        $body = $this->validBody(['creation_token' => \Core\Creation\CreationToken::draw()]);

        $this->submit($body);
        unset($_SESSION['_rental_request_receipt']);
        $second = $this->submit($body);

        $this->assertSame(self::SENT, $second->getHeaders()['Location'] ?? null);
        $receipt = \Modules\Rental\Booking\RequestReceipt::read($assetId) ?? self::fail('no receipt');
        $this->assertFalse($receipt['acknowledged']);
    }

    public function testASignedInDoubleSendWithItsOwnAddressLandsBothOnTheTrackingPage(): void
    {
        $this->createAsset();
        AuthSession::login(1, 'jeanne.martin@example.be', 'identified');
        $this->twig->addGlobal('is_authenticated', true);
        $body = $this->validBody(['creation_token' => \Core\Creation\CreationToken::draw()], withHumanCheck: false);

        $first = $this->submit($body);
        $second = $this->submit($body);

        $location = (string) ($first->getHeaders()['Location'] ?? '');
        $this->assertStringStartsWith('/locations/suivi/', $location);
        $this->assertSame($location, $second->getHeaders()['Location'] ?? null);
        $this->assertSame(1, $this->bookingCount());
        $this->assertCount(1, $this->sentMail);
    }

    public function testASignedInSecondSendConfirmsWhenTheTrackingTokenCannotBeReadBack(): void
    {
        $assetId = $this->createAsset();
        AuthSession::login(1, 'jeanne.martin@example.be', 'identified');
        $this->twig->addGlobal('is_authenticated', true);
        $body = $this->validBody(['creation_token' => \Core\Creation\CreationToken::draw()], withHumanCheck: false);

        $this->submit($body);
        $this->pdo->prepare('UPDATE rental_bookings SET tracking_token_encrypted = ?')->execute(['unreadable']);
        $second = $this->submit($body);

        $this->assertSame(self::SENT, $second->getHeaders()['Location'] ?? null);
        $this->assertNotNull(\Modules\Rental\Booking\RequestReceipt::read($assetId));
        $this->assertSame(1, $this->bookingCount());
    }

    /** An e-mail that left for the old address is not one the corrected address received. */
    public function testASecondSendAfterAnAddressCorrectionDoesNotClaimTheOldDelivery(): void
    {
        $assetId = $this->createAsset();
        $body = $this->validBody(['creation_token' => \Core\Creation\CreationToken::draw()]);
        $this->submit($body);
        $this->correctTheRenterAddress('corrigee@example.be');
        // The replacement link sent to the corrected address did not leave.
        (new \Modules\Rental\Repository\RentalSentEmailRepository($this->pdo, $this->encryption))->record(
            (int) $this->pdo->query('SELECT id FROM rental_bookings')->fetchColumn(),
            \Modules\Rental\Mail\SentEmail::KIND_TRACKING_LINK,
            'corrigee@example.be',
            'Votre lien de suivi',
            'Corps',
            '',
            [],
            '<l1@unite.test>',
            \Modules\Rental\Mail\SentEmail::STATUS_FAILED,
            new \DateTimeImmutable()
        );

        $this->submit($body);

        $receipt = \Modules\Rental\Booking\RequestReceipt::read($assetId) ?? self::fail('no receipt');
        $this->assertSame('corrigee@example.be', $receipt['email']);
        $this->assertFalse($receipt['acknowledged']);
    }

    /**
     * A manager corrects the address while the second send is being answered:
     * the new tracking link must not reach whoever holds the old one.
     */
    public function testAnAddressCorrectedDuringTheSecondSendGetsNoLinkToTheOldOne(): void
    {
        $this->createAsset();
        AuthSession::login(1, 'jeanne.martin@example.be', 'identified');
        $this->twig->addGlobal('is_authenticated', true);
        $body = $this->validBody(['creation_token' => \Core\Creation\CreationToken::draw()], withHumanCheck: false);
        $this->submit($body);

        $bookings = $this->getMockBuilder(RentalBookingService::class)
            ->setConstructorArgs([$this->bookingRepository, new JournalService(new JournalRepository($this->pdo))])
            ->onlyMethods(['trackingTokenFor'])
            ->getMock();
        $bookings->expects($this->once())->method('trackingTokenFor')->willReturnCallback(
            function (int $id): ?string {
                $this->correctTheRenterAddress('corrigee@example.be');

                return $this->bookingRepository->trackingTokenOf($id);
            }
        );
        (new \ReflectionProperty(RentalRequestController::class, 'bookingService'))
            ->setValue($this->controller, $bookings);

        $second = $this->submit($body);

        $this->assertSame(self::SENT, $second->getHeaders()['Location'] ?? null);
    }

    private function correctTheRenterAddress(string $email): void
    {
        $id = (int) $this->pdo->query('SELECT id FROM rental_bookings')->fetchColumn();
        $booking = $this->bookingRepository->findById($id) ?? self::fail('no booking');
        $this->bookingRepository->replaceRenterEmail($booking, $email);
        $this->bookingRepository->regenerateTrackingToken($id);
    }

    public function testARefusedSendGivesItsTokenBackToTheSamePage(): void
    {
        $this->createAsset();
        $this->assertSame(302, $this->submit($this->validBody(['email' => 'first@example.be']))->getStatusCode());
        $token = \Core\Creation\CreationToken::draw();

        $refused = $this->submit($this->validBody(['creation_token' => $token]));
        $corrected = $this->submit($this->validBody([
            'creation_token' => $token,
            'arrival' => $this->arrival(60),
            'departure' => $this->departure(63),
        ]));

        $this->assertStringContainsString('alert-danger', (string) $refused->getBody());
        $this->assertStringContainsString('value="jeanne.martin@example.be"', (string) $refused->getBody());
        $this->assertSame(self::SENT, $corrected->getHeaders()['Location'] ?? null);
        $this->assertSame(2, $this->bookingCount());
    }

    public function testTheFormCarriesACreationTokenAndLocksItsButton(): void
    {
        $this->createAsset();

        $form = $this->renderForm();

        $this->assertMatchesRegularExpression('/name="creation_token" value="[0-9a-f-]{36}"/', $form);
        $this->assertMatchesRegularExpression('/<form method="post"[^>]*data-submit-lock>/', $form);
        $this->assertStringContainsString('/assets/js/form-submit-lock.js', $form);
    }

    public function testAnUntickedConditionsBoxIsRefused(): void
    {
        $this->createAsset();
        $body = $this->validBody();
        unset($body['accept_conditions']);

        $response = $this->submit($body);

        $this->assertSame(0, $this->bookingCount());
        $this->assertStringContainsString('conditions de location', (string) $response->getBody());
    }

    public function testAnUntickedPrivacyBoxIsRefused(): void
    {
        $this->createAsset();
        $body = $this->validBody();
        unset($body['accept_privacy']);

        $response = $this->submit($body);

        $this->assertSame(0, $this->bookingCount());
        $this->assertStringContainsString('confidentialité', (string) $response->getBody());
    }

    public function testARejectedSubmissionGivesTheVisitorTheirInputBack(): void
    {
        $this->createAsset();
        $body = $this->validBody();
        unset($body['accept_conditions']);

        $body = (string) $this->submit($body)->getBody();

        $this->assertStringContainsString('Jeanne Martin', $body);
        $this->assertStringContainsString('jeanne.martin@example.be', $body);
        $this->assertStringContainsString('Nous arriverons vers 18h.', $body);
    }

    // ── What a submission stores ────────────────────────────────────────

    /**
     * The privacy policy a renter took note of is the version in force
     * (chantier RGPD, IT-06): archived on read, its version on the booking,
     * and the booking's hash that version's — taken on the text without its
     * date, so it stays readable at /rgpd/{version} and proves what was shown.
     */
    public function testThePrivacyPolicyTakenNoteOfIsTheArchivedVersionInForce(): void
    {
        $this->createAsset();

        $this->submit($this->validBody());

        $booking = $this->bookingRepository->findById(1);
        $this->assertNotNull($booking);
        $archived = $this->pdo->query('SELECT version, text_hash FROM privacy_policy_versions')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $archived);
        $this->assertSame($archived[0]['version'], $booking->privacyVersion);
        $this->assertSame($archived[0]['text_hash'], $booking->privacyHash);
        $this->assertSame(RentalBookingService::hashAcceptedText(self::PRIVACY_POLICY), $booking->privacyHash);
    }

    /**
     * The form links to the version of the policy it shows and carries it
     * back (review of #1708): the box points at a text that cannot change
     * under the renter's eyes.
     */
    public function testTheFormLinksToAndCarriesThePrivacyVersionItShows(): void
    {
        $this->createAsset();

        $form = $this->renderForm();

        $version = (string) $this->pdo->query('SELECT version FROM privacy_policy_versions')->fetchColumn();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $version);
        $this->assertStringContainsString('name="privacy_version" value="' . $version . '"', $form);
        $this->assertStringContainsString(
            '<a href="/rgpd/' . $version . '" target="_blank" rel="noopener" data-document-reader="Protection des données">',
            $form
        );
    }

    /**
     * A policy replaced while the form was open: the booking cites the
     * version the form showed, text and hash, as the sign-in box does — and
     * refuses nothing, since taking note is not agreeing. A value that names
     * no archived version records the version in force.
     */
    public function testTheBookingCitesThePrivacyVersionTheFormShowed(): void
    {
        $this->createAsset();
        $shown = \Core\Privacy\Policy\PrivacyPolicyVersion::of(
            '<p>La politique d\'avant.</p>',
            new \DateTimeImmutable('2025-01-01 10:00:00')
        );
        (new \Core\Privacy\Policy\PrivacyPolicyVersionRepository($this->pdo))->insert($shown);

        $this->submit($this->validBody(['privacy_version' => $shown->version]));
        $this->submit($this->validBody([
            'privacy_version' => 'ffffffffffff',
            'arrival' => $this->arrival(60),
            'departure' => $this->departure(63),
        ]));

        $first = $this->bookingRepository->findById(1);
        $second = $this->bookingRepository->findById(2);
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame([$shown->version, $shown->textHash], [$first->privacyVersion, $first->privacyHash]);
        $inForce = \Core\Privacy\Policy\PrivacyPolicyVersion::hashOf(self::PRIVACY_POLICY);
        $this->assertSame(
            [\Core\Privacy\Policy\PrivacyPolicyVersion::versionOf($inForce), $inForce],
            [$second->privacyVersion, $second->privacyHash]
        );
    }

    private const PRIVACY_POLICY = '<p>La politique de protection des données de l\'unité. '
        . '<span id="rgpd-last-updated">Date de publication</span></p>';

    private function privacyPolicy(): \Core\Privacy\PrivacyPolicyService
    {
        $notice = $this->createStub(\Core\View\RgpdContentService::class);
        $notice->method('getDefaultContent')->willReturn(self::PRIVACY_POLICY);

        return new \Core\Privacy\PrivacyPolicyService(
            new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo)),
            $this->editableContentService,
            $notice,
            new \Core\Privacy\Policy\PrivacyPolicyVersionRepository($this->pdo),
            new \Core\Privacy\Policy\PolicyAcknowledgementRepository($this->pdo, $this->encryption)
        );
    }

    public function testTheAcceptedConditionsTextIsRecordedAsItWasShown(): void
    {
        $assetId = $this->createAsset();
        $this->editableContentService->set(
            'rental_asset_' . $assetId . '_conditions',
            '<p>Le local est rendu balayé.</p>',
            'rich_text',
            1
        );

        $this->submit($this->validBody());

        $booking = $this->bookingRepository->findById(1);
        $this->assertNotNull($booking);
        $this->assertNotNull($booking->conditionsVersion);
        $this->assertSame(
            RentalBookingService::hashAcceptedText('<p>Le local est rendu balayé.</p>'),
            $booking->conditionsHash
        );
    }

    /**
     * The whole reason §22.5 gave the conditions a shipped default: while
     * nobody had written any, the form showed no conditions at all and
     * still made the visitor tick « J'accepte les conditions de location ».
     * They accepted an empty string, and the hash attested to it — a proof
     * mechanism working perfectly over nothing.
     */
    public function testAnAssetWithNoWrittenConditionsStillShowsCompleteOnes(): void
    {
        $this->createAsset();

        $form = $this->renderForm();
        $version = $this->conditionsVersionIn($form);

        // The form links to the text rather than carrying it (issue #494);
        // what the link opens is the archived version, and it is complete.
        $this->assertStringContainsString(
            '/locations/local-saint-georges/conditions/' . $version . '"',
            $form
        );
        $archived = $this->conditionsService->find(1, $version);
        $this->assertNotNull($archived);
        $this->assertStringContainsString('Ces conditions s\'appliquent à toute demande', $archived->html);
    }

    /**
     * The defect issue #494 names first: a manager saves new conditions
     * while a family fills in the form. The box they tick was drawn next
     * to the OLD wording, so accepting the new one would attest to a text
     * nobody showed them — refused, their input kept, and the form now
     * carrying the new version.
     */
    public function testASubmissionAgainstConditionsChangedSinceTheFormWasShownIsRefused(): void
    {
        $assetId = $this->createAsset();
        $body = $this->validBody();
        $shown = $body['conditions_version'];

        $this->conditionsService->recordSave($assetId, '<p>Nouvelles conditions.</p>', 1);
        $response = $this->submit($body);
        $page = (string) $response->getBody();

        $this->assertSame(0, $this->bookingCount());
        $this->assertStringContainsString('ont été modifiées pendant que vous remplissiez ce formulaire', $page);
        $this->assertStringContainsString('Jeanne Martin', $page, 'the visitor keeps their input');
        $this->assertNotSame($shown, $this->conditionsVersionIn($page), 'the form now shows the new version');
    }

    /** A form posted with no version at all — a stale page, a script — is the same refusal. */
    public function testASubmissionWithoutAConditionsVersionIsRefused(): void
    {
        $this->createAsset();
        $body = $this->validBody();
        unset($body['conditions_version']);

        $this->submit($body);

        $this->assertSame(0, $this->bookingCount());
    }

    /**
     * The booking points at an ARCHIVED version, and that version is still
     * readable after the manager rewrites the conditions — the proof a
     * booking's hash used to lose on the first edit.
     */
    public function testTheBookingPointsAtAVersionThatOutlivesTheNextEdit(): void
    {
        $assetId = $this->createAsset();
        $this->conditionsService->recordSave($assetId, '<p>Le local est rendu balayé.</p>', 1);

        $this->submit($this->validBody());
        $this->conditionsService->recordSave($assetId, '<p>Le local est rendu lavé.</p>', 1);

        $booking = $this->bookingRepository->findById(1);
        $this->assertNotNull($booking);
        $accepted = $this->conditionsService->find($assetId, (string) $booking->conditionsVersion);
        $this->assertNotNull($accepted);
        $this->assertSame('<p>Le local est rendu balayé.</p>', $accepted->html);
        $this->assertSame($accepted->hash, $booking->conditionsHash);
    }

    public function testTheAcceptedTextIsTheStandardOneWhenTheUnitWroteNone(): void
    {
        $this->createAsset();

        $this->submit($this->validBody());

        $booking = $this->bookingRepository->findById(1);
        $this->assertNotNull($booking);
        $this->assertSame(
            RentalBookingService::hashAcceptedText(StandardTemplates::conditions()),
            $booking->conditionsHash,
            'The hash must attest to the text that was actually on screen.'
        );
    }

    // ── Required fields (§22.5) ─────────────────────────────────────────

    public function testTheFormAsksForAPhoneAndAPurposeAsRequired(): void
    {
        $this->createAsset();

        $form = (string) preg_replace('/\s+/', ' ', $this->renderForm());

        foreach (['phone', 'purpose'] as $field) {
            $this->assertMatchesRegularExpression(
                '/<input[^>]*id="' . $field . '"[^>]*required/',
                $form,
                $field . ' must be required in the browser too.'
            );
        }
    }

    public function testTheFormCarriesTheTwoExamplesTheChantierAsksFor(): void
    {
        $this->createAsset();

        $form = $this->renderForm();

        $this->assertStringContainsString('Week-end de section', $form);
        $this->assertStringContainsString('Unité du Petit Ry SV025', $form);
    }

    /**
     * Server-side, because a `required` attribute is a convenience for the
     * visitor and never a guarantee to the unit.
     */
    public function testASubmissionWithoutAPhoneIsRefusedAndStoresNothing(): void
    {
        $this->createAsset();

        $response = $this->submit($this->validBody(['phone' => '  ']));

        $this->assertStringContainsString('téléphone est obligatoire', (string) $response->getBody());
        $this->assertSame(0, $this->bookingCount());
    }

    public function testASubmissionWithoutAPurposeIsRefusedAndStoresNothing(): void
    {
        $this->createAsset();

        $response = $this->submit($this->validBody(['purpose' => '']));

        $this->assertStringContainsString("objet de la location est obligatoire", (string) $response->getBody());
        $this->assertSame(0, $this->bookingCount());
    }

    /**
     * And the organisation stays optional, deliberately: a family letting
     * the hall for a communion has none, and making it mandatory only makes
     * them invent an answer.
     */
    public function testASubmissionWithoutAnOrganisationIsAccepted(): void
    {
        $this->createAsset();

        $this->submit($this->validBody(['organisation' => '']));

        $this->assertSame(1, $this->bookingCount());
        $this->assertNull($this->bookingRepository->findById(1)?->renterOrganisation);
    }

    public function testTheOrganisationFieldIsNotMarkedRequired(): void
    {
        $this->createAsset();

        $form = (string) preg_replace('/\s+/', ' ', $this->renderForm());

        $this->assertDoesNotMatchRegularExpression(
            '/<input[^>]*id="organisation"[^>]*required/',
            $form
        );
    }

    // ── The billing coordinates (#1944) ─────────────────────────────────

    public function testTheFormAsksTheBillingAddressAndCountryAsRequiredAndTheRestAsOptional(): void
    {
        $this->createAsset();

        $form = (string) preg_replace('/\s+/', ' ', $this->renderForm());

        $this->assertStringContainsString('Coordonnées de facturation', $form);
        $this->assertStringContainsString('Votre adresse est nécessaire pour établir le contrat de location.', $form);
        $this->assertStringContainsString('Vous pourrez modifier ces coordonnées depuis votre page de suivi.', $form);
        foreach (['billing_address', 'billing_country'] as $required) {
            $this->assertMatchesRegularExpression('/<input[^>]*name="' . $required . '"[^>]*required/', $form);
        }
        foreach (['billing_name', 'billing_email', 'billing_vat_number', 'billing_enterprise_number', 'billing_reference'] as $optional) {
            $this->assertMatchesRegularExpression('/<input[^>]*name="' . $optional . '"/', $form);
            $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="' . $optional . '"[^>]*required/', $form);
        }
        $this->assertMatchesRegularExpression('/<input[^>]*name="billing_country"[^>]*value="BE"/', $form);
        // The on-site contact stays on the tracking page: the request does
        // not ask it.
        $this->assertStringNotContainsString('on_site_contact_name', $form);
        // And the name is the contact's, never asked twice.
        $this->assertSame(1, substr_count($form, 'name="name"'));
    }

    public function testAnIndividualRequestStoresTheAddressWithTheBooking(): void
    {
        $this->createAsset();

        $this->submit($this->validBody(['organisation' => '']));

        $this->assertSame(1, $this->bookingCount());
        $billing = $this->bookingRepository->findBillingIdentity(1);
        $this->assertSame('Rue des Tilleuls 12, 1300 Wavre', $billing['address']);
        $this->assertSame('BE', $billing['country']);
        $this->assertNull($billing['name']);
        $this->assertNull($billing['vat_number']);
    }

    public function testAnOrganisationRequestStoresEveryBillingField(): void
    {
        $this->createAsset();

        $this->submit($this->validBody([
            'billing_name' => 'ASBL Les Scouts de Nulle Part',
            'billing_address' => '  Place Communale 1, 4000 Liège ',
            'billing_country' => 'be',
            'billing_email' => 'tresorerie@example.be',
            'billing_vat_number' => 'BE0123456789',
            'billing_enterprise_number' => '0123.456.789',
            'billing_reference' => 'BC-2026-14',
        ]));

        $this->assertSame([
            'name' => 'ASBL Les Scouts de Nulle Part',
            'address' => 'Place Communale 1, 4000 Liège',
            'country' => 'BE',
            'vat_number' => 'BE0123456789',
            'enterprise_number' => '0123.456.789',
            'email' => 'tresorerie@example.be',
            'reference' => 'BC-2026-14',
        ], $this->bookingRepository->findBillingIdentity(1));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusedBilling(): iterable
    {
        yield 'no address' => [['billing_address' => ''], "adresse de facturation est obligatoire"];
        yield 'a blank address' => [['billing_address' => "  \t "], "adresse de facturation est obligatoire"];
        yield 'no country' => [['billing_country' => ''], 'pays de facturation est obligatoire'];
        yield 'a blank country' => [['billing_country' => '   '], 'pays de facturation est obligatoire'];
        yield 'a country of three letters' => [['billing_country' => 'BEL'], 'deux lettres'];
        yield 'a country in digits' => [['billing_country' => '32'], 'deux lettres'];
        yield 'an address over the limit' => [['billing_address' => str_repeat('a', 501)], 'dépasse 500'];
        yield 'a company name over the limit' => [['billing_name' => str_repeat('a', 201)], 'dépasse 200'];
        yield 'a VAT number over the limit' => [['billing_vat_number' => str_repeat('1', 33)], 'dépasse 32'];
        yield 'a reference over the limit' => [['billing_reference' => str_repeat('r', 101)], 'dépasse 100'];
        yield 'an invalid billing email' => [['billing_email' => 'pas-une-adresse'], "n'est pas une adresse valide"];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedBilling')]
    public function testRefusedBillingStoresNothingNotifiesNobodyAndKeepsTheInput(array $overrides, string $message): void
    {
        $this->addManager($this->createAsset(), 'gestion@example.be');

        $response = (string) $this->submit($this->validBody($overrides + ['billing_reference' => 'BC-77']))->getBody();

        $this->assertStringContainsString($message, html_entity_decode($response, ENT_QUOTES));
        $this->assertSame(0, $this->bookingCount());
        $this->assertSame([], $this->notifications);
        $this->assertSame([], $this->sentMail);
        $this->assertStringContainsString('Jeanne Martin', $response);
        if (!isset($overrides['billing_reference'])) {
            $this->assertStringContainsString('value="BC-77"', $response);
        }
    }

    public function testAContractCanBeGeneratedFromWhatTheRequestGaveWithoutAskingAgain(): void
    {
        $assetId = $this->createAsset();
        $this->assetRepository->saveContractDetails($assetId, 'Rue du Local 1, 1300 Wavre', 14);

        $this->submit($this->validBody());

        $booking = $this->bookingRepository->findById(1);
        $asset = $this->assetRepository->findById($assetId);
        $this->assertNotNull($booking);
        $this->assertNotNull($asset);
        $this->documentService->assertContractCanBeGenerated($booking, $asset);
        $this->addToAssertionCount(1);
    }

    public function testTheQuotedPriceIsSnapshottedOntoTheBooking(): void
    {
        // Three nights at 120,00 €: what the renter was shown is what is
        // stored, so a later tariff change never rewrites history.
        $this->createAsset();

        $this->submit($this->validBody());

        $booking = $this->bookingRepository->findById(1);
        $this->assertNotNull($booking);
        $this->assertNotNull($booking->estimatedPrice);
        $this->assertSame(36000, $booking->estimatedPrice->totalCents);
    }

    public function testAnAssetWithNoTariffSnapshotsNoPriceAtAll(): void
    {
        // The public estimate block already refuses to show a 0,00 € table
        // (RentalPublicController's `has_tariff`). Snapshotting it at
        // submission froze the same figure onto the booking, where the
        // renter reads it as the price agreed.
        $this->createAssetWithoutTariff();

        $this->submit($this->validBody());

        $booking = $this->bookingRepository->findById(1);
        $this->assertNotNull($booking);
        $this->assertNull($booking->estimatedPrice);
    }

    /**
     * The tracking page says what the renter has to do next — the very
     * sentence their acknowledgement ended with (#708, IT-15): one source,
     * so the two cannot disagree.
     */
    public function testTheTrackingPageSaysWhatTheEmailsSay(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $body = (string) preg_replace('/\s+/', ' ', $this->space($bookingId, $token));
        $this->assertSame(1, preg_match('#<p class="mb-0" data-renter-next-step> (.*?) </p>#', $body, $match));
        $sentence = html_entity_decode($match[1], ENT_QUOTES);

        $this->assertStringStartsWith('Rien à faire de votre côté', $sentence);
        $acknowledgement = $this->sentMail[0]['text'] ?? '';
        $this->assertStringContainsString("Et maintenant ?\n" . $sentence, (string) $acknowledgement);
    }

    public function testTheTrackingPageOffersATariffOnRequestRatherThanZeroEuros(): void
    {
        $this->createAssetWithoutTariff();
        [$bookingId, $token] = $this->submitAndTrack();

        $body = $this->space($bookingId, $token);

        $this->assertStringContainsString('Tarif sur demande', $body);
        $this->assertStringContainsString('proposition de prix', $body);
        $this->assertStringNotContainsString('0,00', $body);
    }

    public function testTheTrackingPageStillShowsARealPriceWhenThereIsOne(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $body = $this->space($bookingId, $token);

        $this->assertStringContainsString('360,00', $body);
        $this->assertStringNotContainsString('Tarif sur demande', $body);
    }

    /**
     * The sentence says who the listed people are — and is only true above
     * a list of managers (#708, IT-04).
     */
    public function testTheContactsSectionSaysWhoTheListedPeopleAre(): void
    {
        $assetId = $this->createAsset();
        $this->addManager($assetId, 'contact@example.org', true);
        [$bookingId, $token] = $this->submitAndTrack();
        $this->confirm($bookingId);

        $body = $this->space($bookingId, $token);

        $this->assertStringContainsString(
            "Les personnes de l'unité qui gèrent cette location. Contactez-les pour toute question sur votre réservation.",
            $body
        );
    }

    public function testTheContactsSentenceIsAbsentWhenOnlyTheEmergencyNumberIsShown(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->confirm($bookingId);

        $body = $this->space($bookingId, $token);

        $this->assertStringContainsString("Numéro d'urgence pendant votre séjour", $body);
        $this->assertStringNotContainsString("Les personnes de l'unité qui gèrent cette location.", $body);
    }

    /**
     * Public, bookable, and with no rate configured at all — the state a
     * unit is in between publishing an asset and filling in its tariffs.
     */
    private function createAssetWithoutTariff(): int
    {
        return $this->assetRepository->create(
            'Local',
            'Local Saint-Georges',
            'local-saint-georges',
            null,
            1,
            null,
            null,
            '+32 470 00 00 00',
            true
        );
    }

    public function testNoRenterIdentityIsStoredInClear(): void
    {
        $this->createAsset();
        $this->submit($this->validBody());

        $raw = (string) json_encode(
            $this->pdo->query('SELECT * FROM rental_bookings')->fetch(\PDO::FETCH_ASSOC)
        );

        foreach (['Jeanne Martin', 'jeanne.martin@example.be', '+32 495 11 22 33', 'Les Scouts de Nulle Part', 'Week-end de section', 'Nous arriverons vers 18h.', 'Rue des Tilleuls'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }

    public function testNoRenterIdentityReachesTheJournal(): void
    {
        $this->createAsset();
        $this->submit($this->validBody());

        $journal = (string) json_encode($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC));

        $this->assertStringContainsString('LOC-', $journal);
        foreach (['Jeanne Martin', 'jeanne.martin@example.be', '+32 495 11 22 33', 'Nous arriverons vers 18h.', 'Rue des Tilleuls'] as $secret) {
            $this->assertStringNotContainsString($secret, $journal);
        }
    }

    public function testTheTrackingTokenNeverReachesTheJournal(): void
    {
        $this->createAsset();
        $this->submit($this->validBody());
        $token = $this->tokenMailedTo('jeanne.martin@example.be');

        $journal = (string) json_encode($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC));

        $this->assertStringNotContainsString($token, $journal);
    }

    // ── The emails ──────────────────────────────────────────────────────

    public function testTheRenterGetsAnAcknowledgementCarryingTheirTrackingLink(): void
    {
        $this->createAsset();
        $this->submit($this->validBody());

        $renterMail = $this->mailTo('jeanne.martin@example.be');
        $this->assertNotNull($renterMail);
        $this->assertStringStartsWith('[LOC-', $renterMail['subject']);
        $this->assertStringContainsString('/locations/suivi/1/', $renterMail['html']);
        $this->assertStringContainsString('/locations/suivi/1/', $renterMail['text']);
        $this->assertArrayHasKey('Message-ID', $renterMail['headers']);
    }

    /**
     * Issue #1114, SECURITY.md §16: the acknowledgement leaves at once,
     * unread by anybody, signed as the unit, to the address the form was
     * given. On an anonymous request it carries none of the visitor's text
     * — a marker typed into every free-text field is in none of its parts.
     */
    public function testAnAnonymousRequestsAcknowledgementCarriesNothingTheVisitorTyped(): void
    {
        $this->createAsset();
        $markers = [
            'name' => 'Zorglubnom Marqueur',
            'organisation' => 'Zorglub-organisation',
            'purpose' => 'Zorglub-objet',
            'comment' => 'Zorglub-commentaire',
        ];

        $this->submit($this->validBody($markers));

        $this->assertSame(1, $this->bookingCount());
        $renterMail = $this->mailTo('jeanne.martin@example.be');
        $this->assertNotNull($renterMail);
        foreach (['subject', 'html', 'text'] as $part) {
            $this->assertStringNotContainsString('Zorglub', $renterMail[$part], "the {$part} echoes the visitor");
        }
        $this->assertStringContainsString('Bonjour Madame, Monsieur,', $renterMail['text']);
        $this->assertStringContainsString('/locations/suivi/1/', $renterMail['text']);
    }

    /**
     * Issue #1114, through the public form: a third request from one
     * address while two holds run is recorded, but takes no dates — and a
     * stay longer than AUTOMATIC_HOLD_MAX_NIGHTS never does.
     */
    public function testTheFormGivesNoAutomaticHoldPastTheCapOrToALongStay(): void
    {
        $this->createAsset();

        foreach ([[30, 33], [40, 43], [50, 53]] as [$from, $to]) {
            $this->submit($this->validBody([
                'arrival' => $this->arrival($from),
                'departure' => $this->arrival($to),
            ]));
        }
        $this->submit($this->validBody([
            'email' => 'autre.famille@example.be',
            'arrival' => $this->arrival(60),
            'departure' => $this->arrival(60 + RentalBookingService::AUTOMATIC_HOLD_MAX_NIGHTS + 1),
        ]));

        $holds = $this->pdo->query('SELECT hold_until FROM rental_bookings ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(4, $holds, 'every request is recorded');
        $this->assertNotNull($holds[0]);
        $this->assertNotNull($holds[1]);
        $this->assertNull($holds[2], 'the third request from one address holds nothing');
        $this->assertNull($holds[3], 'a stay longer than the ceiling holds nothing');
    }

    /**
     * Issue #1263, through the public form: the address a visitor types is
     * theirs to change at every request, so a fourth request from one
     * source is recorded without a hold whatever address it carries — and
     * is answered exactly like the others, the visitor never learning which
     * ceiling played.
     */
    public function testTheFormGivesNoAutomaticHoldToAFourthRequestFromOneSourceWhateverTheAddress(): void
    {
        $this->createAsset();

        $responses = [];
        foreach ([[30, 33], [40, 43], [50, 53], [60, 63]] as $n => [$from, $to]) {
            $responses[] = $this->submit($this->validBody([
                'email' => 'famille' . $n . '@example.be',
                'arrival' => $this->arrival($from),
                'departure' => $this->arrival($to),
            ]));
        }

        $stmt = $this->pdo->prepare('SELECT hold_until FROM rental_bookings ORDER BY id');
        $stmt->execute();
        $holds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(4, $holds, 'every request is recorded');
        $this->assertNotNull($holds[0]);
        $this->assertNotNull($holds[1]);
        $this->assertNotNull($holds[2]);
        $this->assertNull($holds[3], 'the fourth request from one source holds nothing');

        $this->assertSame(
            $responses[0]->getStatusCode(),
            $responses[3]->getStatusCode(),
            'the visitor is answered the same whichever ceiling played'
        );
        $stmt = $this->pdo->prepare('SELECT request_source_blind_index FROM rental_bookings ORDER BY id');
        $stmt->execute();
        $sources = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, array_unique(array_slice($sources, 0, 3)), 'the three holds carry the same source');
        $this->assertNotNull($sources[0]);
        $this->assertNull($sources[3], 'the request that took no hold keeps nothing to count by');
        $this->assertNotContains('203.0.113.7', $sources, 'a blind index, never the address');
    }

    /**
     * The source ceiling on its own: three holds from this source on ANOTHER
     * asset, then a fourth request to an asset far below its own ceiling. It
     * holds nothing: the source's ceiling crosses assets, and is read both by
     * the form's answer (automaticHoldDaysFor()) and again, under the asset's
     * lock, when the request is written (#1263). What this test pins is the
     * result, whichever of the two catches it.
     */
    public function testTheSourceCeilingHoldsAcrossAssetsThroughTheForm(): void
    {
        $this->createAsset();
        $otherAssetId = $this->assetRepository->create('Local', 'Autre local', 'autre-local', null, 1, null, null, '+32 470 00 00 00', true);
        $now = new \DateTimeImmutable();
        foreach ([40, 50, 60] as $n => $days) {
            $this->bookingRepository->create(
                $otherAssetId,
                'LOC-SRC00' . $n,
                $this->arrival($days),
                $this->arrival($days + 3),
                1,
                10,
                null,
                ['name' => 'Autre Famille', 'email' => 'famille' . $n . '@example.be', 'phone' => '+32 470 12 34 56', 'purpose' => 'Camp'],
                null,
                $now->modify('+2 days'),
                \Modules\Rental\Booking\HoldOrigin::AUTOMATIC,
                'v1',
                null,
                'v1',
                null,
                $now,
                null,
                '203.0.113.7'
            );
        }

        $this->submit($this->validBody([
            'email' => 'nouvelle.famille@example.be',
            'arrival' => $this->arrival(30),
            'departure' => $this->arrival(33),
        ]));

        $stmt = $this->pdo->prepare('SELECT hold_until FROM rental_bookings WHERE asset_id = ?');
        $stmt->execute([1]);
        $holds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $holds, 'the request is recorded');
        $this->assertNull($holds[0], 'the source already holds three: this one waits');
    }

    /** « x+1@ », « x+2@ » and « x+3@ » are one address: the third waits. */
    public function testThePlusTagOfAnAddressDoesNotGetRoundTheCapThroughTheForm(): void
    {
        $this->createAsset();

        foreach ([[30, 33, 'visiteur+1@example.be'], [40, 43, 'visiteur+2@example.be'], [50, 53, 'visiteur+3@example.be']] as [$from, $to, $email]) {
            $this->submit($this->validBody([
                'email' => $email,
                'arrival' => $this->arrival($from),
                'departure' => $this->arrival($to),
            ]));
        }

        $holds = $this->pdo->query('SELECT hold_until FROM rental_bookings ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(3, $holds);
        $this->assertNotNull($holds[0]);
        $this->assertNotNull($holds[1]);
        $this->assertNull($holds[2], 'the third address with the same base holds nothing');
    }

    /** A signed-in account is traceable: its acknowledgement keeps the name. */
    public function testASignedInRequestsAcknowledgementGreetsTheRenterByName(): void
    {
        $this->createAsset();
        AuthSession::login(1, 'chief@test.be', 'chief');
        $this->twig->addGlobal('is_authenticated', true);

        $this->submit($this->validBody(withHumanCheck: false));

        $renterMail = $this->mailTo('jeanne.martin@example.be');
        $this->assertNotNull($renterMail);
        $this->assertStringContainsString('Bonjour Jeanne Martin,', $renterMail['text']);
    }

    // ── « Nouvelle demande de location » (#708, IT-05) ─────────────────

    public function testEveryReachableManagerOfTheAssetIsNotifiedAndNobodyElseIs(): void
    {
        $assetId = $this->createAsset();
        $first = $this->addAccount('gestionnaire1@test.be');
        $this->addManager($assetId, 'gestionnaire1@test.be');
        $second = $this->addAccount('gestionnaire2@test.be');
        $this->addManager($assetId, 'gestionnaire2@test.be');

        $otherAssetId = $this->assetRepository->create('Local', 'Autre', 'autre', null, 1, null, null, null, true);
        $this->addAccount('pas-concerne@test.be');
        $this->addManager($otherAssetId, 'pas-concerne@test.be');
        $this->addAccount('staffdu@test.be');
        $this->unitStaff = [$this->addManager($otherAssetId, 'staffdu@test.be')];

        $this->submit($this->validBody());

        $this->assertCount(1, $this->notifications);
        $this->assertSame('rental.new_request', $this->notifications[0]['typeId']);
        $accounts = array_column($this->notifications[0]['recipients'], 'userAccountId');
        sort($accounts);
        $this->assertSame([$first, $second], $accounts);
    }

    public function testWithNoReachableManagerTheStaffIsNotifiedInstead(): void
    {
        $assetId = $this->createAsset();
        // A manager who never logged in: nobody on the asset can be told.
        $this->addManager($assetId, 'jamais.connecte@test.be');
        $staffAccount = $this->addAccount('staffdu@test.be');
        $otherAssetId = $this->assetRepository->create('Local', 'Autre', 'autre', null, 1, null, null, null, true);
        $this->unitStaff = [$this->addManager($otherAssetId, 'staffdu@test.be')];

        $this->submit($this->validBody());

        $this->assertSame([$staffAccount], array_column($this->notifications[0]['recipients'] ?? [], 'userAccountId'));
    }

    /**
     * No renter identity — the asset and the dates say what it is — and a
     * link to the booking itself, behind a real permission check.
     */
    public function testTheNotificationCarriesNoRenterIdentityAndLinksToTheBooking(): void
    {
        $assetId = $this->createAsset();
        $this->addAccount('gestionnaire@test.be');
        $this->addManager($assetId, 'gestionnaire@test.be');

        $this->submit($this->validBody());

        $payload = $this->notifications[0]['payload'] ?? [];
        $this->assertSame('/mes-locations/local-saint-georges/reservations/1', $payload['url'] ?? null);
        $this->assertStringContainsString('Local Saint-Georges', (string) ($payload['title'] ?? ''));
        $text = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        foreach (['Jeanne Martin', 'jeanne.martin@example.be', '+32 495 11 22 33', 'Nous arriverons vers 18h.', '/locations/suivi/'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    /** The direct email is gone: only the renter is mailed. */
    public function testNoManagerIsMailedDirectlyAnyMore(): void
    {
        $assetId = $this->createAsset();
        $this->addAccount('gestionnaire@test.be');
        $this->addManager($assetId, 'gestionnaire@test.be');

        $this->submit($this->validBody());

        $this->assertSame(['jeanne.martin@example.be'], array_values(array_unique(array_column($this->sentMail, 'to'))));
    }

    public function testAnAssetWithNoManagerStillAcceptsTheRequest(): void
    {
        // A misconfigured asset must not lose a booking; the request lands
        // and shows up on the managed page all the same.
        $this->createAsset();

        $this->assertSame(302, $this->submit($this->validBody())->getStatusCode());
        $this->assertSame(1, $this->bookingCount());
    }

    /**
     * The managers cannot be looked up — their table is gone here — and
     * the renter is none the wiser: the request is stored, acknowledged,
     * and nothing on their screen speaks of a notification.
     */
    public function testManagersWhoCannotBeLookedUpCostTheRenterNothing(): void
    {
        $assetId = $this->createAsset();
        $this->addAccount('gestionnaire@test.be');
        $this->addManager($assetId, 'gestionnaire@test.be');
        $this->pdo->exec('DROP TABLE rental_asset_managers');

        $response = $this->submit($this->validBody());

        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(self::SENT, $response->getHeaders()['Location']);
        $this->assertSame(1, $this->bookingCount());
        $this->assertNotNull($this->mailTo('jeanne.martin@example.be'), 'the acknowledgement still goes out');
        $this->assertSame([], $this->notifications);
        $this->assertNull(\Core\Http\FlashMessage::get());

        // Nobody was told, and that is now said (#1221): one warning with
        // the kind of failure and the booking, never a name or an address.
        $entries = $this->pdo->query(
            "SELECT category, level, description, context FROM event_log
             WHERE event_type = 'rental_manager_notification_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $entries);
        $this->assertSame('rental', $entries[0]['category']);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertStringContainsString('PDOException', $entries[0]['description']);
        $this->assertSame(['booking_id' => 1], json_decode((string) $entries[0]['context'], true));
        $this->assertStringNotContainsString('gestionnaire@test.be', serialize($entries));
    }

    /**
     * Nobody can be told and there is no journal to say so: the request is
     * still stored and acknowledged, and the failure goes to the server's
     * log (the kind of failure and the booking, never an address).
     */
    public function testManagersWhoCannotBeToldFallBackToTheServerLogWithoutAJournal(): void
    {
        $assetId = $this->createAsset();
        $this->addAccount('gestionnaire@test.be');
        $this->addManager($assetId, 'gestionnaire@test.be');
        $this->pdo->exec('DROP TABLE rental_asset_managers');
        (new \ReflectionProperty($this->controller, 'journalService'))->setValue($this->controller, null);
        $log = tempnam(sys_get_temp_dir(), 'serverlog');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->submit($this->validBody());
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $written = (string) file_get_contents($log);
        unlink($log);
        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, $this->bookingCount());
        $this->assertStringContainsString('managers could not be told of a new request (PDOException)', $written);
        $this->assertStringContainsString('booking #1', $written);
        $this->assertStringNotContainsString('gestionnaire@test.be', $written);
    }

    /**
     * The acknowledgement the transport refuses: the request is kept, the
     * page says the unit will send the link again — and still gives no link
     * (#2024). The managers are told all the same.
     */
    public function testAnAcknowledgementThatCannotLeaveKeepsTheRequestAndSaysTheUnitWillSendTheLink(): void
    {
        $assetId = $this->createAsset();
        $manager = $this->addAccount('gestionnaire@test.be');
        $this->addManager($assetId, 'gestionnaire@test.be');
        $this->refusedRecipient = 'jeanne.martin@example.be';

        $response = $this->submit($this->validBody());

        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(self::SENT, $response->getHeaders()['Location']);
        $this->assertSame(1, $this->bookingCount());
        $this->assertNull($this->mailTo('jeanne.martin@example.be'));
        $this->assertNull(\Core\Http\FlashMessage::get());
        $page = $this->confirmation();
        $text = (string) preg_replace('/\s+/', ' ', (string) $page->getBody());
        $this->assertStringContainsString('Votre demande est enregistrée', $text);
        $this->assertStringContainsString("n'a pas pu partir", $text);
        $this->assertStringContainsString("L'unité vous le renverra", $text);
        $this->assertStringNotContainsString("vient d'être envoyé", $text);
        $this->assertStringNotContainsString('lien de cette page', $text);
        $this->assertStringNotContainsString('/locations/suivi/', $text);
        $this->assertSame([$manager], array_column($this->notifications[0]['recipients'] ?? [], 'userAccountId'));
        // Issue #2076: the unit learns it has to send the link — in the
        // managers' notification, the journal, and on the file.
        $this->assertStringContainsString(
            "L'accusé de réception n'a pas pu partir",
            (string) ($this->notifications[0]['payload']['body'] ?? '')
        );
        $logged = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'rental_acknowledgement_failed'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $logged);
        $this->assertStringNotContainsString('jeanne.martin', (string) $logged[0]);
        $bookingId = (int) $this->pdo->query('SELECT id FROM rental_bookings')->fetchColumn();
        $sentEmails = new \Modules\Rental\Repository\RentalSentEmailRepository($this->pdo, $this->encryption);
        $this->assertTrue($sentEmails->acknowledgementUndelivered($bookingId));
    }

    /** An acknowledgement that left says nothing more to the managers (issue #2076). */
    public function testAnAcknowledgementThatLeftAddsNothingToTheManagersNotification(): void
    {
        $assetId = $this->createAsset();
        $this->addAccount('gestionnaire@test.be');
        $this->addManager($assetId, 'gestionnaire@test.be');

        $this->submit($this->validBody());

        $this->assertStringNotContainsString('accusé', (string) ($this->notifications[0]['payload']['body'] ?? ''));
        $bookingId = (int) $this->pdo->query('SELECT id FROM rental_bookings')->fetchColumn();
        $sentEmails = new \Modules\Rental\Repository\RentalSentEmailRepository($this->pdo, $this->encryption);
        $this->assertFalse($sentEmails->acknowledgementUndelivered($bookingId));
    }

    // ── The link goes to the mailbox, never to the browser (#2024) ──────

    public function testAnAnonymousVisitorGetsAConfirmationAndNeverTheTrackingLink(): void
    {
        $this->createAsset();

        $response = $this->submit($this->validBody(['email' => 'victime@example.org']));

        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(self::SENT, $response->getHeaders()['Location']);
        $this->assertNull(\Core\Http\FlashMessage::get());
        $page = $this->confirmation();
        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringContainsString('victime@example.org', (string) $page->getBody());
        $this->assertMatchesRegularExpression('/LOC-[2-9A-HJKMNP-Z]{6}/', (string) $page->getBody());
        // The holder of the mailbox has the link; the browser has it nowhere.
        $this->assertTokenIsNowhereInTheBrowser($this->tokenMailedTo('victime@example.org'), $response, $page);
        // A reload confirms again.
        $this->assertSame(200, $this->confirmation()->getStatusCode());
    }

    public function testAVisitorSignedInWithTheTypedAddressGoesStraightToTheTrackingPage(): void
    {
        $this->createAsset();
        AuthSession::login(1, 'jeanne.martin@example.be', 'identified');
        $this->twig->addGlobal('is_authenticated', true);

        $response = $this->submit($this->validBody(['email' => ' Jeanne.Martin@example.be '], withHumanCheck: false));

        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $this->assertMatchesRegularExpression(
            '#^/locations/suivi/1/[0-9a-f]{64}$#',
            (string) $response->getHeaders()['Location']
        );
        $this->assertNull(\Core\Http\FlashMessage::get());
        // The page nobody was sent to confirms nothing.
        $this->assertSame('/locations/local-saint-georges', $this->confirmation()->getHeaders()['Location']);
    }

    public function testThatVisitorIsToldWhenTheirLinkCouldNotLeave(): void
    {
        $this->createAsset();
        AuthSession::login(1, 'jeanne.martin@example.be', 'identified');
        $this->twig->addGlobal('is_authenticated', true);
        $this->refusedRecipient = 'jeanne.martin@example.be';

        $this->submit($this->validBody(withHumanCheck: false));

        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('warning', $flash['type'] ?? null);
        $this->assertStringContainsString("L'unité vous le renverra", $flash['message'] ?? '');
        $this->assertStringNotContainsString('lien de cette page', $flash['message'] ?? '');
    }

    public function testASignedInVisitorWhoTypesAnotherAddressGetsNoLinkEither(): void
    {
        $this->createAsset();
        AuthSession::login(1, 'chief@test.be', 'chief');
        $this->twig->addGlobal('is_authenticated', true);

        $response = $this->submit($this->validBody(withHumanCheck: false));

        $this->assertSame(self::SENT, $response->getHeaders()['Location'] ?? null);
        $this->assertTokenIsNowhereInTheBrowser(
            $this->tokenMailedTo('jeanne.martin@example.be'),
            $response,
            $this->confirmation()
        );
    }

    public function testTheConfirmationWithoutARequestLeadsBackToTheAsset(): void
    {
        $this->createAsset();

        $response = $this->confirmation();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/locations/local-saint-georges', $response->getHeaders()['Location']);
        $this->assertSame(404, $this->confirmation('inconnu')->getStatusCode());
    }

    // ── The tracking page ───────────────────────────────────────────────

    /** The tracking token as its holder gets it: from the acknowledgement (#2024). */
    private function tokenMailedTo(string $address): string
    {
        $text = $this->mailTo($address)['text'] ?? '';
        $this->assertSame(1, preg_match('#/locations/suivi/\d+/([0-9a-f]{64})#', $text, $match), $text);

        return $match[1];
    }

    private function confirmation(string $slug = 'local-saint-georges'): \Core\Http\Response
    {
        return $this->controller->submitted(
            new Request('GET', '/locations/' . $slug . '/demande/envoyee', [], [], [], []),
            ['slug' => $slug]
        );
    }

    /** Nothing the browser holds — answer, address, flash, session — carries the token. */
    private function assertTokenIsNowhereInTheBrowser(string $token, \Core\Http\Response ...$responses): void
    {
        foreach ($responses as $response) {
            $seen = (string) $response->getBody() . serialize($response->getHeaders());
            $this->assertStringNotContainsString($token, $seen);
            $this->assertStringNotContainsString('/locations/suivi/', $seen);
        }
        $this->assertStringNotContainsString($token, serialize($_SESSION));
    }

    /**
     * @return array{to: string, subject: string, html: string, text: string, headers: array<string, string>}|null
     */
    private function mailTo(string $address): ?array
    {
        foreach ($this->sentMail as $mail) {
            if ($mail['to'] === $address) {
                return $mail;
            }
        }

        return null;
    }

    private function track(
        int $bookingId,
        string $token,
        \Modules\Rental\Booking\TrackingPage $page = \Modules\Rental\Booking\TrackingPage::DASHBOARD
    ): \Core\Http\Response {
        $path = $page->url('/locations/suivi/' . $bookingId . '/' . $token);
        $action = match ($page) {
            \Modules\Rental\Booking\TrackingPage::DASHBOARD => 'tracking',
            \Modules\Rental\Booking\TrackingPage::MESSAGES => 'trackingMessages',
            \Modules\Rental\Booking\TrackingPage::INFORMATION => 'trackingInformation',
            \Modules\Rental\Booking\TrackingPage::COORDINATES => 'trackingCoordinates',
        };

        return $this->controller->{$action}(
            new Request('GET', $path, [], [], [], []),
            ['id' => (string) $bookingId, 'token' => $token]
        );
    }

    /**
     * The four pages of the tracking space, one after the other (#2003):
     * what a test finds there is on one of them, what it does not find is
     * on none.
     */
    private function space(int $bookingId, string $token): string
    {
        $html = '';
        foreach (\Modules\Rental\Booking\TrackingPage::cases() as $page) {
            $html .= (string) $this->track($bookingId, $token, $page)->getBody();
        }

        return $html;
    }

    /** @return array{0: int, 1: string} */
    /**
     * The asset the scenarios book, as the object
     * `RentalOperationsService::requestChange()` now takes — it validates a
     * renter's new dates against the asset's own rules rather than only
     * parsing them (IT-03).
     */
    private function trackedAsset(): RentalAsset
    {
        $asset = $this->assetRepository->findBySlug('local-saint-georges');
        $this->assertNotNull($asset);

        return $asset;
    }

    private function submitAndTrack(): array
    {
        $response = $this->submit($this->validBody());
        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());

        return [1, $this->tokenMailedTo('jeanne.martin@example.be')];
    }

    /** #1944: the tracking page shows what the request gave, in the same fields. */
    public function testTheTrackingPageShowsTheBillingTheRequestGave(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $page = (string) preg_replace('/\s+/', ' ', $this->space($bookingId, $token));

        $this->assertMatchesRegularExpression(
            '/<input[^>]*name="billing_address"[^>]*value="Rue des Tilleuls 12, 1300 Wavre"/',
            $page
        );
        $this->assertMatchesRegularExpression('/<input[^>]*name="billing_address"[^>]*required/', $page);
        $this->assertMatchesRegularExpression('/<input[^>]*name="billing_country"[^>]*required/', $page);
        $this->assertStringContainsString('on_site_contact_name', $page);
    }

    /**
     * The request brings the address, never the responsible person on site:
     * the box stays open as a task until they are named (#1944 review), so
     * the one thing still to give is not folded behind « Enregistrées ».
     */
    public function testTheBoxStaysATaskUntilTheResponsiblePersonOnSiteIsNamed(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $fresh = $this->space($bookingId, $token);
        $this->assertStringContainsString('À compléter', $fresh);
        $this->assertStringContainsString('class="collapse show" id="facturation-body"', $fresh);

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_address' => 'Rue des Tilleuls 12, 1300 Wavre',
            'billing_country' => 'BE',
            'on_site_contact_name' => 'Paul Lemaire',
            'on_site_contact_phone' => '0470 98 76 54',
        ]);

        $done = $this->space($bookingId, $token);
        $this->assertStringContainsString('Enregistrées', $done);
        $this->assertStringContainsString('class="collapse" id="facturation-body"', $done);
    }

    public function testTheRenterCorrectsTheBillingFromTheTrackingPage(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $response = $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_address' => 'Rue Neuve 3, 1000 Bruxelles',
            'billing_country' => 'fr',
            'billing_name' => 'ASBL Les Tilleuls',
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $billing = $this->bookingRepository->findBillingIdentity($bookingId);
        $this->assertSame('Rue Neuve 3, 1000 Bruxelles', $billing['address']);
        $this->assertSame('FR', $billing['country']);
        $this->assertSame('ASBL Les Tilleuls', $billing['name']);
    }

    // ── « Envoyer un message » from the tracking page (#1966, lot C) ────

    private function withThread(): void
    {
        $journal = new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo));
        $log = new \Modules\Rental\Repository\RentalSentEmailRepository($this->pdo, $this->encryption);
        (new \ReflectionProperty(RentalRequestController::class, 'threadService'))->setValue(
            $this->controller,
            new \Modules\Rental\Service\RentalThreadService(
                new \Modules\Rental\Repository\RentalRenterMessageRepository($this->pdo, $this->encryption),
                new \Modules\Rental\Repository\RentalUnreadMessageRepository($this->pdo),
                new \Modules\Rental\Repository\RentalMessageVisibilityRepository($this->pdo),
                $log,
                $this->bookingRepository,
                $this->createStub(\Modules\Rental\Service\RentalBookingMailService::class),
                $journal
            )
        );
    }

    /** @return list<string> what the renter wrote, as stored */
    private function renterMessages(int $bookingId): array
    {
        return array_map(
            static fn(\Modules\Rental\Mail\RenterMessage $m): string => $m->body,
            (new \Modules\Rental\Repository\RentalRenterMessageRepository($this->pdo, $this->encryption))
                ->findForBooking($bookingId)
        );
    }

    public function testTheRenterWritesToTheUnitFromTheirPage(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();

        $response = $this->postToTracking('sendMessage', $bookingId, $token, ['body' => 'Peut-on arriver à 17h ?']);

        $this->assertSame(302, $response->getStatusCode());
        // Back on Messages, where the message now shows (#2003).
        $this->assertSame(
            '/locations/suivi/' . $bookingId . '/' . $token . '/messages',
            $response->getHeaders()['Location']
        );
        $this->assertSame(['Peut-on arriver à 17h ?'], $this->renterMessages($bookingId));
        $unread = (new \Modules\Rental\Repository\RentalUnreadMessageRepository($this->pdo))->countsFor([$bookingId]);
        $this->assertSame([$bookingId => 1], $unread);
    }

    public function testARegeneratedTokenOrAnotherBookingsTokenWritesNothing(): void
    {
        $this->createAsset();
        [$bookingId, $oldToken] = $this->submitAndTrack();
        $assetId = (int) $this->bookingRepository->findById($bookingId)?->assetId;
        $other = $this->bookingRepository->create(
            $assetId, 'LOC-W9Y8X7', '2027-08-01', '2027-08-04', 1, 20, null,
            ['name' => 'Paul Durand', 'email' => 'paul@example.be', 'phone' => null, 'organisation' => null,
                'purpose' => null, 'comment' => null],
            null, null, null, 'v1', str_repeat('0', 64), 'v1', str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );
        [$otherId, $otherToken] = [$other['id'], $other['tracking_token']];
        $this->withThread();
        $this->bookingRepository->regenerateTrackingToken($bookingId);

        $this->assertSame(404, $this->postToTracking('sendMessage', $bookingId, $oldToken, ['body' => 'Bonjour'])
            ->getStatusCode());
        $this->assertSame(404, $this->postToTracking('sendMessage', $bookingId, $otherToken, ['body' => 'Bonjour'])
            ->getStatusCode());
        $this->assertSame([], $this->renterMessages($bookingId));
        $this->assertSame([], $this->renterMessages($otherId));
    }

    public function testAMessageWithoutAValidCsrfTokenIsRefused(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();

        $response = $this->postToTracking('sendMessage', $bookingId, $token, [
            '_csrf_token' => 'forged',
            'body' => 'Bonjour',
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->renterMessages($bookingId));
    }

    public function testACancelledBookingStillTakesAMessageWhileItsLinkWorks(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();
        $this->bookingRepository->setStatus($bookingId, \Modules\Rental\Booking\BookingStatus::CANCELLED, new \DateTimeImmutable());

        $this->postToTracking('sendMessage', $bookingId, $token, ['body' => 'Et notre acompte ?']);

        $this->assertSame(['Et notre acompte ?'], $this->renterMessages($bookingId));
    }

    public function testAMessageOverTwoThousandCharactersIsRefusedAndSaid(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();

        $this->postToTracking('sendMessage', $bookingId, $token, ['body' => str_repeat('a', 2001)]);

        $this->assertSame([], $this->renterMessages($bookingId));
        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
    }

    /**
     * The three answers the form gets (#1966, lot F): sent, empty, and too
     * many in the hour — each said by a flash on the page it returns to.
     */
    public function testTheFormSaysSentEmptyOrTooManyInAFlash(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();
        \Core\Http\FlashMessage::get();

        $this->postToTracking('sendMessage', $bookingId, $token, ['body' => "  \n "]);
        $this->assertSame(
            ['type' => 'error', 'message' => "Écrivez votre message avant de l'envoyer."],
            \Core\Http\FlashMessage::get()
        );

        for ($i = 1; $i <= \Modules\Rental\Service\RentalThreadService::MAX_RENTER_MESSAGES_PER_HOUR; $i++) {
            $this->postToTracking('sendMessage', $bookingId, $token, ['body' => 'Message ' . $i]);
            $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
        }
        $this->postToTracking('sendMessage', $bookingId, $token, ['body' => 'Encore un']);
        $this->assertSame(
            [
                'type' => 'error',
                'message' => 'Vous avez envoyé beaucoup de messages en peu de temps : réessayez dans une heure.',
            ],
            \Core\Http\FlashMessage::get()
        );
        $this->assertCount(
            \Modules\Rental\Service\RentalThreadService::MAX_RENTER_MESSAGES_PER_HOUR,
            $this->renterMessages($bookingId)
        );
    }

    // ── The four pages, and a message sent without leaving (#2003) ──────

    public function testEveryPageCarriesTheNavigationTheContextAndTheHeaders(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();
        $base = '/locations/suivi/' . $bookingId . '/' . $token;
        $reference = (string) $this->bookingRepository->findById($bookingId)?->reference;

        foreach (\Modules\Rental\Booking\TrackingPage::cases() as $page) {
            $response = $this->track($bookingId, $token, $page);
            $body = (string) $response->getBody();

            $this->assertSame(200, $response->getStatusCode(), $page->value);
            $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control'] ?? null, $page->value);
            $this->assertStringContainsString($reference, $body);
            $this->assertStringContainsString('Local Saint-Georges', $body);
            foreach (\Modules\Rental\Booking\TrackingPage::cases() as $linked) {
                $this->assertStringContainsString('href="' . $linked->url($base) . '"', $body, $page->value);
            }
            $this->assertSame(1, preg_match_all('/<a[^>]*aria-current="page"[^>]*>/', $body, $current));
            $this->assertStringContainsString('href="' . $page->url($base) . '"', $current[0][0]);
        }
    }

    public function testEveryPageRefusesAWrongTokenAnotherBookingAndAnUnknownOneAlike(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();

        foreach (\Modules\Rental\Booking\TrackingPage::cases() as $page) {
            $wrong = $this->track($bookingId, str_repeat('f', 64), $page);
            $unknown = $this->track(9999, $token, $page);
            $this->assertSame(404, $wrong->getStatusCode(), $page->value);
            $this->assertSame(404, $unknown->getStatusCode(), $page->value);
            $this->assertSame((string) $unknown->getBody(), (string) $wrong->getBody(), $page->value);
        }
    }

    public function testWithoutTheThreadThereIsNoMessagesPage(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        (new \ReflectionProperty(RentalRequestController::class, 'threadService'))->setValue($this->controller, null);

        $messages = \Modules\Rental\Booking\TrackingPage::MESSAGES;
        $this->assertSame(404, $this->track($bookingId, $token, $messages)->getStatusCode());
        $this->assertStringNotContainsString(
            '/' . $token . '/messages',
            (string) $this->track($bookingId, $token)->getBody()
        );
    }

    /** Each action comes back to the page it belongs to, refused or not. */
    public function testTheBillingFormComesBackToCoordinates(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $coordinates = '/locations/suivi/' . $bookingId . '/' . $token . '/coordonnees';

        foreach ([
            ['billing_address' => 'Rue Neuve 3, 1000 Bruxelles', 'billing_country' => 'BE'],
            ['billing_address' => '', 'billing_country' => 'BE'],
            ['_csrf_token' => 'forged'],
        ] as $body) {
            $response = $this->postToTracking('saveBillingIdentity', $bookingId, $token, $body);
            $this->assertSame($coordinates, $response->getHeaders()['Location'] ?? null);
        }
    }

    /** @return array<string, mixed> */
    private function sendAsync(int $bookingId, string $token, string $body, string $key): array
    {
        $response = $this->postToTracking(
            'sendMessage',
            $bookingId,
            $token,
            ['body' => $body, 'message_key' => $key],
            async: true
        );

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testAMessageSentFromThePageIsAnsweredInJsonAndLeavesNoFlash(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();
        \Core\Http\FlashMessage::get();

        $data = $this->sendAsync($bookingId, $token, 'Peut-on arriver à 17h ?', str_repeat('a', 32));

        $this->assertTrue($data['success']);
        $this->assertTrue($data['message_kept']);
        $this->assertStringContainsString('Votre message a été envoyé', $data['message']);
        $this->assertSame(['Peut-on arriver à 17h ?'], $this->renterMessages($bookingId));
        $this->assertNull(\Core\Http\FlashMessage::get());
    }

    /** The answer was lost and the renter tries again: kept once, said the same. */
    public function testTheSameSubmissionSentAgainIsKeptOnce(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();
        $key = str_repeat('a', 32);

        $first = $this->sendAsync($bookingId, $token, 'Bonjour', $key);
        $this->assertSame($first, $this->sendAsync($bookingId, $token, 'Bonjour', $key));
        $this->assertSame(['Bonjour'], $this->renterMessages($bookingId));

        // Other words, or the same ones written anew, are another message.
        $this->sendAsync($bookingId, $token, 'Bonjour encore', $key);
        $this->sendAsync($bookingId, $token, 'Bonjour', str_repeat('b', 32));
        $this->assertCount(3, $this->renterMessages($bookingId));
    }

    public function testARefusedMessageIsNotKeptAndCanBeSentAgain(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();
        $key = str_repeat('a', 32);

        $refused = $this->sendAsync($bookingId, $token, str_repeat('x', 2001), $key);
        $this->assertFalse($refused['success']);
        $this->assertFalse($refused['message_kept']);
        $this->assertStringContainsString('2000 caractères', $refused['message']);

        $this->assertTrue($this->sendAsync($bookingId, $token, 'Plus court', $key)['message_kept']);
        $this->assertSame(['Plus court'], $this->renterMessages($bookingId));
    }

    public function testAnAsynchronousMessageMeetsTheSameChecks(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->withThread();

        $forged = $this->postToTracking(
            'sendMessage',
            $bookingId,
            $token,
            ['_csrf_token' => 'forged', 'body' => 'Bonjour'],
            async: true
        );
        $this->assertSame(403, $forged->getStatusCode());
        $this->assertFalse(json_decode((string) $forged->getBody(), true)['success']);
        $wrong = $this->postToTracking('sendMessage', $bookingId, str_repeat('f', 64), ['body' => 'Bonjour'], async: true);
        $this->assertSame(404, $wrong->getStatusCode());
        $this->assertSame([], $this->renterMessages($bookingId));
    }

    /**
     * What the renter wrote shows on their page, escaped, and what a member
     * wrote them is signed with the member's display name and the unit's —
     * never the member's surname nor address (#1966, lot F).
     */
    public function testThePageShowsTheExchangeAndSignsTheUnitsSideWithoutAnAddress(): void
    {
        $assetId = $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $memberId = $this->addManager($assetId, 'xavier.membre@example.be');
        $this->withThread();
        (new \Modules\Rental\Repository\RentalSentEmailRepository($this->pdo, $this->encryption))->record(
            $bookingId,
            \Modules\Rental\Mail\SentEmail::KIND_WRITTEN,
            'jean@example.be',
            'Un message',
            'Corps',
            '',
            [],
            '<w1@unite.test>',
            \Modules\Rental\Mail\SentEmail::STATUS_SENT,
            new \DateTimeImmutable('-1 day'),
            new \Modules\Rental\Mail\WrittenBy('Oui, le brasero est permis.', $memberId, null)
        );
        $this->postToTracking('sendMessage', $bookingId, $token, ['body' => '<b>Merci</b> !']);
        \Core\Http\FlashMessage::get();

        $page = $this->trackedText($bookingId, $token);

        $this->assertStringContainsString('Vos échanges avec nous', $page);
        $this->assertStringContainsString('Oui, le brasero est permis.', $page);
        $this->assertMatchesRegularExpression('/Prénom, Unité Test · <time/', $page);
        $this->assertStringNotContainsString('xavier.membre@example.be', $page);
        $this->assertStringNotContainsString('Prénom Nom', $page);
        $this->assertStringContainsString('&lt;b&gt;Merci&lt;/b&gt; !', $page);
        $this->assertMatchesRegularExpression('/Vous · page de suivi · <time/', $page);
    }

    /**
     * The renter cannot empty what the contract needs from their side
     * either (#1944): the same rule as the request form.
     *
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusedTrackedBilling(): iterable
    {
        yield 'the address emptied' => [['billing_address' => ' ', 'billing_country' => 'BE'], 'adresse de facturation est obligatoire'];
        yield 'the country emptied' => [['billing_address' => 'Rue Neuve 3', 'billing_country' => ''], 'pays de facturation est obligatoire'];
        yield 'a country in full' => [['billing_address' => 'Rue Neuve 3', 'billing_country' => 'Belgique'], 'deux lettres'];
    }

    /**
     * @param array<string, string> $fields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedTrackedBilling')]
    public function testTheTrackingPageRefusesBillingTheContractCannotUse(array $fields, string $message): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, $fields);

        $this->assertStringContainsString($message, (string) (\Core\Http\FlashMessage::get()['message'] ?? ''));
        $this->assertSame(
            'Rue des Tilleuls 12, 1300 Wavre',
            $this->bookingRepository->findBillingIdentity($bookingId)['address'],
            'nothing was written'
        );
    }

    public function testAValidTokenOpensTheRentersOwnPage(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $response = $this->track($bookingId, $token);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('LOC-', (string) $response->getBody());
    }

    public function testTheRentersPageShowsTheAgreedPriceOnceThereIsOne(): void
    {
        // Booking\RentalBooking::effectivePrice() exists so the renter's
        // page and the manager's panel can never show different figures.
        // Reading `estimatedPrice` here left this page on the frozen
        // estimate for ever, while the manager was being told "le locataire
        // le voit immédiatement sur sa page de suivi".
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        $this->assertNotNull($booking->estimatedPrice);

        $this->bookingRepository->setAgreedPrice($bookingId, new PriceQuote(
            lines: [new PriceLine('Forfait négocié', 1, 40000, 40000, PriceLine::RULE_MANUAL, isManual: true)],
            totalCents: 40000,
            nights: $booking->estimatedPrice->nights,
            persons: $booking->estimatedPrice->persons,
            quantity: 1,
            billingUnit: $booking->estimatedPrice->billingUnit
        ));

        $body = $this->space($bookingId, $token);

        $this->assertStringContainsString('Forfait négocié', $body);
        $this->assertStringContainsString('400,00', $body);
    }

    public function testTheRenterReadsTheirDatesInFrenchNotAsStoredRows(): void
    {
        // The one page a renter ever sees was printing `arrivalDate` raw,
        // so their acknowledgement email and their tracking page disagreed
        // about what the same stay looks like.
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $body = $this->space($bookingId, $token);

        $arrival = new \DateTimeImmutable($this->arrival());
        $departure = new \DateTimeImmutable($this->departure());

        $this->assertStringContainsString($arrival->format('d/m/Y'), $body);
        $this->assertStringContainsString($departure->format('d/m/Y'), $body);

        // The stored form appears nowhere: the renter has no date input to
        // pre-fill any more (#927, chantier §2.2).
        foreach ([$arrival, $departure] as $date) {
            $this->assertStringNotContainsString($date->format('Y-m-d'), $body);
        }
    }

    public function testAWrongTokenIsA404(): void
    {
        $this->createAsset();
        [$bookingId] = $this->submitAndTrack();

        $this->assertSame(404, $this->track($bookingId, str_repeat('f', 64))->getStatusCode());
    }

    public function testAnEmptyTokenIsA404(): void
    {
        $this->createAsset();
        [$bookingId] = $this->submitAndTrack();

        $this->assertSame(404, $this->track($bookingId, '')->getStatusCode());
    }

    public function testAnUnknownBookingIsRefusedTheSameWayAsAWrongToken(): void
    {
        // Identical answers, or the page becomes an oracle for which
        // references exist.
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->assertSame($this->track($bookingId, 'wrong')->getStatusCode(), $this->track(9999, $token)->getStatusCode());
    }

    public function testOneRentersTokenNeverOpensAnotherRentersBooking(): void
    {
        // The IDOR that matters: bookings are numbered 1, 2, 3… and the id
        // is right there in the URL. Only the token may decide.
        $this->createAsset();
        [, $firstToken] = $this->submitAndTrack();

        $second = $this->submit($this->validBody([
            'arrival' => $this->arrival(60),
            'departure' => $this->departure(63),
            'name' => 'Marc Dupont',
            'email' => 'marc.dupont@example.be',
        ]));
        $this->assertSame(302, $second->getStatusCode(), (string) $second->getBody());

        $this->assertSame(404, $this->track(2, $firstToken)->getStatusCode());
    }

    public function testTheTrackingPageShowsTheEmergencyPhoneAndRenterContactsOnly(): void
    {
        $assetId = $this->createAsset();
        $this->addManager($assetId, 'contact@test.be', isRenterContact: true);
        $this->addManager($assetId, 'interne@test.be', isRenterContact: false);
        [$bookingId, $token] = $this->submitAndTrack();
        $this->confirm($bookingId);

        $body = $this->space($bookingId, $token);

        // The emergency phone is for the renter of the asset and nobody else
        // — it is on this page and on no public one.
        $this->assertStringContainsString('+32 470 00 00 00', $body);
        $this->assertStringContainsString('contact@test.be', $body);
        $this->assertStringNotContainsString('interne@test.be', $body);
    }

    private function confirm(int $bookingId): void
    {
        $this->assertTrue($this->bookingRepository->compareAndSetStatus(
            $bookingId,
            BookingStatus::RECEIVED,
            BookingStatus::CONFIRMED,
            new \DateTimeImmutable()
        ));
    }

    /** @return array<string, array{?BookingStatus}> */
    public static function statusesWithoutContacts(): array
    {
        return [
            'received' => [null],
            'contract_sent' => [BookingStatus::CONTRACT_SENT],
            'refused' => [BookingStatus::REFUSED],
            'expired' => [BookingStatus::EXPIRED],
        ];
    }

    /**
     * #1538: anyone who fills in the form lands on the tracking page, so a
     * request — or a booking that died — shows neither a manager's details
     * nor the emergency number, on the page or in the feed. It says how to
     * reach the unit instead.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('statusesWithoutContacts')]
    public function testOnlyAConfirmedBookingShowsTheContacts(?BookingStatus $status): void
    {
        $assetId = $this->createAsset();
        $this->addManager($assetId, 'contact@test.be', isRenterContact: true);
        [$bookingId, $token] = $this->submitAndTrack();
        if ($status !== null) {
            $this->assertTrue($this->bookingRepository->compareAndSetStatus(
                $bookingId,
                BookingStatus::RECEIVED,
                $status,
                new \DateTimeImmutable()
            ));
        }

        $page = $this->space($bookingId, $token);
        $feed = (string) $this->feed($bookingId, $token)->getBody();

        foreach (['page' => $page, 'feed' => $feed] as $where => $body) {
            $this->assertStringNotContainsString('contact@test.be', $body, $where);
            $this->assertStringNotContainsString('+32 470 00 00 00', $body, $where);
            $this->assertStringNotContainsString('+32470000000', $body, $where);
        }
        $this->assertStringNotContainsString('Vos contacts', $page);
        $this->assertStringContainsString("répondez simplement à l'un des e-mails", $page);
    }

    public function testAConfirmedBookingShowsTheContactsOnThePageAndInTheFeed(): void
    {
        $assetId = $this->createAsset();
        $this->addManager($assetId, 'contact@test.be', isRenterContact: true);
        [$bookingId, $token] = $this->submitAndTrack();
        $this->confirm($bookingId);

        $page = $this->space($bookingId, $token);
        $feed = (string) $this->feed($bookingId, $token)->getBody();

        $this->assertStringContainsString('Vos contacts', $page);
        $this->assertStringContainsString('contact@test.be', $page);
        $this->assertStringNotContainsString("répondez simplement à l'un des e-mails", $page);
        $this->assertStringContainsString('contact@test.be', $feed);
        $this->assertStringContainsString('Urgence', $feed);
    }

    /** #1538: the feed's address carries the token and its body the contacts. */
    public function testTheFeedIsNeverKeptByASharedCache(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->assertSame(
            'private, no-store',
            $this->feed($bookingId, $token)->getHeaders()['Cache-Control'] ?? null
        );
    }

    // ── The renter's own ICS feed (§6.32) ───────────────────────────────

    /**
     * @param array<string, string> $params
     */
    private function feed(int $bookingId, string $token): \Core\Http\Response
    {
        return $this->controller->renterFeed(
            new Request(
                'GET',
                '/locations/suivi/' . $bookingId . '/' . $token . '/calendrier.ics',
                [],
                [],
                [],
                []
            ),
            ['id' => (string) $bookingId, 'token' => $token]
        );
    }

    public function testAValidTokenGetsAnIcsCarryingTheStay(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $response = $this->feed($bookingId, $token);
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/calendar; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertStringContainsString('attachment; filename="location.ics"', (string) ($response->getHeaders()['Content-Disposition'] ?? ''));

        $this->assertStringContainsString('BEGIN:VCALENDAR', $body);
        $this->assertStringContainsString('END:VCALENDAR', $body);
        $this->assertStringContainsString('BEGIN:VEVENT', $body);
        $this->assertStringContainsString('DTSTART', $body);
        // The stay itself, not an empty calendar.
        $this->assertStringContainsString(str_replace('-', '', $this->arrival()), $body);
    }

    /**
     * The same refusal as everywhere else on this controller, and for the
     * same reason: a distinct answer for "no such booking" would map out
     * which references exist.
     */
    public function testAWrongTokenGetsA404AndNoCalendarAtAll(): void
    {
        $this->createAsset();
        [$bookingId] = $this->submitAndTrack();

        $response = $this->feed($bookingId, str_repeat('f', 64));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString('BEGIN:VCALENDAR', (string) $response->getBody());
    }

    public function testAnUnknownBookingGetsTheSame404(): void
    {
        $this->createAsset();
        [, $token] = $this->submitAndTrack();

        $response = $this->feed(999999, $token);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAnEmptyTokenOpensNothing(): void
    {
        $this->createAsset();
        [$bookingId] = $this->submitAndTrack();

        $this->assertSame(404, $this->feed($bookingId, '')->getStatusCode());
    }

    /**
     * The failure that would matter most: one renter's token handing back
     * another renter's stay. The feed is keyed on the booking id AND the
     * token, and a valid token for booking A must not open booking B.
     */
    public function testOneRentersTokenNeverOpensAnotherRentersFeed(): void
    {
        $this->createAsset();
        [$firstId, $firstToken] = $this->submitAndTrack();

        $second = $this->submit($this->validBody([
            'arrival' => $this->arrival(90),
            'departure' => $this->departure(93),
            'name' => 'Autre Locataire',
            'email' => 'autre@example.org',
        ]));
        $this->assertSame(302, $second->getStatusCode(), (string) $second->getBody());
        $secondId = $firstId + 1;
        $secondToken = $this->tokenMailedTo('autre@example.org');

        $this->assertSame(404, $this->feed($secondId, $firstToken)->getStatusCode());
        $this->assertSame(404, $this->feed($firstId, $secondToken)->getStatusCode());

        // And each one still opens its own.
        $this->assertSame(200, $this->feed($firstId, $firstToken)->getStatusCode());
        $this->assertSame(200, $this->feed($secondId, $secondToken)->getStatusCode());
    }

    /**
     * One booking, one event — never the other renter's dates, name or
     * reference alongside it.
     */
    public function testTheFeedCarriesThisBookingAndNothingElse(): void
    {
        $this->createAsset();
        [$firstId, $firstToken] = $this->submitAndTrack();
        $this->submit($this->validBody([
            'arrival' => $this->arrival(90),
            'departure' => $this->departure(93),
            'name' => 'Autre Locataire',
            'email' => 'autre@example.org',
        ]));

        $body = (string) $this->feed($firstId, $firstToken)->getBody();

        $this->assertSame(1, substr_count($body, 'BEGIN:VEVENT'));
        $this->assertStringNotContainsString('Autre Locataire', $body);
        $this->assertStringNotContainsString('autre@example.org', $body);
        $this->assertStringNotContainsString(str_replace('-', '', $this->arrival(90)), $body);
    }

    // ── Change requests from the renter's side (§6.16, §6.17) ───────────

    /**
     * @param array<string, string> $body
     */
    private function postToTracking(
        string $action,
        int $bookingId,
        string $token,
        array $body,
        bool $async = false
    ): \Core\Http\Response {
        $body['_csrf_token'] ??= CsrfGuard::generateToken();
        $_POST = $body;

        $path = '/locations/suivi/' . $bookingId . '/' . $token . '/' . match ($action) {
            'saveBillingIdentity' => 'facturation',
            'sendMessage' => 'message',
            default => 'contrat',
        };

        return $this->controller->{$action}(
            new Request('POST', $path, [], $body, [], $async ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []),
            ['id' => (string) $bookingId, 'token' => $token]
        );
    }

    // ── The type of request is derived, never chosen (IT-03) ────────────

    // ── The renter's own billing coordinates (IT-03, §22.6) ─────────────

    public function testTheTrackingPageAsksForBillingCoordinatesOnlyAsATask(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        // A booking made before #1944, when the request form asked none:
        // the tracking page is where it is completed.
        $this->bookingRepository->saveBillingIdentity($bookingId, []);

        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('Vos coordonnées de facturation', $body);
        $this->assertStringContainsString('À compléter', $body);
        // The country is offered as BE, as on the request form.
        $this->assertMatchesRegularExpression(
            '/<input[^>]*name="billing_country"[^>]*value="BE"/',
            (string) preg_replace('/\s+/', ' ', $body)
        );

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_name' => 'Les Amis du Sart ASBL',
            'billing_address' => 'Rue du Sart 4, 5000 Namur',
            'billing_vat_number' => 'BE0123456789',
            'on_site_contact_name' => 'Paul Lemaire',
            'on_site_contact_phone' => '0470 98 76 54',
            'billing_country' => 'be',
        ]);

        $stored = $this->bookingRepository->findBillingIdentity($bookingId);
        $this->assertSame('Les Amis du Sart ASBL', $stored['name']);
        $this->assertSame('BE0123456789', $stored['vat_number']);
        // Upper-cased on the way in by the repository both sides share.
        $this->assertSame('BE', $stored['country']);

        $filled = $this->space($bookingId, $token);
        $this->assertStringContainsString('Enregistrées', $filled);
        $this->assertStringNotContainsString('À compléter', $filled);
    }

    /**
     * Once a contract has gone out, billing coordinates filled in or
     * corrected after it void nothing (#927, chantier §2.3): only the
     * countersignature of a modification replaces a contract, and the
     * renter is told nothing about a contract to come.
     */
    public function testBillingCoordinatesAfterTheSendVoidNoContract(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        \Core\Http\FlashMessage::get();
        $billing = static fn(string $address): array => [
            'billing_name' => 'Les Amis du Sart ASBL',
            'billing_address' => $address,
            'billing_country' => 'be',
        ];

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, $billing('Rue du Moulin 3, 5000 Namur'));
        $this->postToTracking('saveBillingIdentity', $bookingId, $token, $billing('Place Saint-Aubain 1, 5000 Namur'));

        $this->assertSame(
            'Vos coordonnées de facturation ont été enregistrées.',
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
        foreach ($this->documentService->forBooking($bookingId) as $document) {
            $this->assertFalse($document->isSuperseded());
        }
    }

    /**
     * The renter changes nothing from their page (#927, chantier §2.2): no
     * form to ask for other dates or another head count, no answer to a
     * proposal, no « Annuler ma demande ». They contact the unit, whose
     * contacts the page lists.
     */
    public function testTheTrackingPageOffersNoChangeNorCancellation(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $body = $this->space($bookingId, $token);

        $this->assertStringNotContainsString('Modifier votre demande', $body);
        $this->assertStringNotContainsString("Demander l'annulation", $body);
        $this->assertStringNotContainsString('/demande"', $body);
        $this->assertStringNotContainsString('/reponse"', $body);
        $this->assertFalse(method_exists($this->controller, 'requestChange'));
        $this->assertFalse(method_exists($this->controller, 'decideProposal'));
    }

    /**
     * **Nothing is invoiced for a letting that never happened.** The page
     * hides the block on a refused, cancelled or expired booking, and a
     * hidden form is not a rule: the token still reaches the route.
     */
    public function testBillingCoordinatesAreRefusedOnAnAbandonedBooking(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->bookingRepository->compareAndSetStatus(
            $bookingId,
            BookingStatus::RECEIVED,
            BookingStatus::REFUSED,
            new \DateTimeImmutable('2027-02-01 10:00:00')
        );

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_name' => 'Trop tard ASBL',
        ]);

        $this->assertNull($this->bookingRepository->findBillingIdentity($bookingId)['name']);
    }

    /**
     * And a CLOSED booking is exactly the one being invoiced, which is why
     * the guard reads `isAbandoned()` and not `isFinal()`.
     */
    public function testBillingCoordinatesAreStillAcceptedOnAClosedBooking(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $now = new \DateTimeImmutable('2027-02-01 10:00:00');
        $this->bookingRepository->compareAndSetStatus($bookingId, BookingStatus::RECEIVED, BookingStatus::CONFIRMED, $now);
        $this->bookingRepository->compareAndSetStatus($bookingId, BookingStatus::CONFIRMED, BookingStatus::CLOSED, $now);

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_name' => 'Les Amis du Sart ASBL',
            'billing_address' => 'Rue du Sart 4, 5000 Namur',
            'billing_country' => 'BE',
        ]);

        $this->assertSame(
            'Les Amis du Sart ASBL',
            $this->bookingRepository->findBillingIdentity($bookingId)['name']
        );
    }

    public function testBillingCoordinatesNeedTheRightToken(): void
    {
        $this->createAsset();
        [$bookingId] = $this->submitAndTrack();

        $response = $this->postToTracking('saveBillingIdentity', $bookingId, str_repeat('f', 64), [
            'billing_name' => 'Quelqu\'un d\'autre',
        ]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertNull($this->bookingRepository->findBillingIdentity($bookingId)['name']);
    }

    /**
     * Stored encrypted, like every other identity the module holds — and
     * the point of asking the renter rather than a manager is that nobody
     * has to retype it.
     */
    public function testTheRentersBillingCoordinatesAreEncryptedAtRest(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_name' => 'Les Amis du Sart ASBL',
            'billing_address' => 'Rue du Sart 4, 5000 Namur',
            'billing_country' => 'BE',
        ]);

        $stmt = $this->pdo->prepare('SELECT billing_name_encrypted FROM rental_bookings WHERE id = ?');
        $stmt->execute([$bookingId]);
        $raw = (string) $stmt->fetchColumn();

        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('Amis du Sart', $raw);
    }

    /**
     * The contract names the group's responsible person on site (issue
     * #977); the renter gives them in the same form, and a post that does
     * not carry the fields leaves them as they were.
     */
    public function testTheRenterNamesTheResponsiblePersonOnSite(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('Responsable du groupe sur place', $body);
        $this->assertStringContainsString('sans votre adresse, il ne peut pas être établi', $body);

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_address' => 'Rue Haute 12, 1000 Bruxelles',
            'billing_country' => 'BE',
            'on_site_contact_name' => 'Paul Lemaire',
            'on_site_contact_phone' => '0470 98 76 54',
        ]);
        $this->assertSame(
            ['name' => 'Paul Lemaire', 'phone' => '0470 98 76 54'],
            $this->bookingRepository->findOnSiteContact($bookingId)
        );
        $this->assertStringContainsString('Paul Lemaire', $this->space($bookingId, $token));

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_name' => 'ASBL',
            'billing_address' => 'Rue Haute 12, 1000 Bruxelles',
            'billing_country' => 'BE',
        ]);
        $this->assertSame('Paul Lemaire', $this->bookingRepository->findOnSiteContact($bookingId)['name']);
    }

    /**
     * A crafted post whose contact no column could hold is refused WHOLE:
     * the billing half is not written either, and the renter is told why.
     */
    public function testAnOverLongContactWritesNothingAtAll(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->postToTracking('saveBillingIdentity', $bookingId, $token, [
            'billing_name' => 'Les Amis du Sart ASBL',
            'billing_address' => 'Rue Haute 12, 1000 Bruxelles',
            'billing_country' => 'BE',
            'on_site_contact_name' => str_repeat('a', 201),
            'on_site_contact_phone' => '0470 98 76 54',
        ]);

        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringContainsString('Responsable du groupe sur place', (string) ($flash['message'] ?? ''));
        $identity = $this->bookingRepository->findBillingIdentity($bookingId);
        $this->assertNull($identity['name']);
        // Still the address the request gave, not the one posted.
        $this->assertSame('Rue des Tilleuls 12, 1300 Wavre', $identity['address']);
        $this->assertSame(['name' => null, 'phone' => null], $this->bookingRepository->findOnSiteContact($bookingId));
    }

    public function testTheTrackingPageNeverShowsAnInternalComment(): void
    {
        // §6.6: the page does not even load them, which is stronger than a
        // template remembering to hide them.
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);

        $this->operationsService->addComment($booking, 1, 'Groupe difficile, surveiller la cuisine.');

        $body = $this->space($bookingId, $token);

        $this->assertStringNotContainsString('Groupe difficile', $body);
        $this->assertStringNotContainsString('surveiller la cuisine', $body);
    }

    public function testTheTrackingPageOffersNoDownloadAtAll(): void
    {
        // §6.24/§6.26: an external renter downloads nothing from this site.
        // Their contract and invoice reach them by email and only by email,
        // and the tracking token is a capability for THIS page, never a
        // file credential. If a download link ever appears here, it is a
        // new exception to SECURITY.md §6 that the spec says must not
        // exist.
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $body = $this->space($bookingId, $token);

        $this->assertStringNotContainsString('/fichier/', $body);
        $this->assertStringNotContainsString('/file/', $body);
        $this->assertStringNotContainsString('download', strtolower($body));
        $this->assertStringNotContainsString('.pdf', strtolower($body));
    }

    public function testTheTrackingPageShowsThePriceTheRenterWasQuoted(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $body = $this->space($bookingId, $token);

        $this->assertStringContainsString('360,00', $body);
    }

    // ── The contract's two signatures (#708, IT-16) ─────────────────────

    /** The contract generated and sent, as the unit's answer. */
    private function sendTheContract(int $bookingId): void
    {
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        // What a contract cannot be generated without (issue #977): the
        // asset's address, and the renter's — given here unless the test did.
        $this->assetRepository->saveContractDetails($booking->assetId, 'Chemin du Camp 4, 1300 Wavre', 90);
        if ($this->bookingRepository->findBillingIdentity($bookingId)['address'] === null) {
            $this->bookingRepository->saveBillingIdentity($bookingId, ['address' => 'Rue Haute 12, 1000 Bruxelles']);
        }
        $contract = $this->documentService->generate(
            $booking,
            $this->trackedAsset(),
            \Modules\Rental\Document\DocumentType::CONTRACT,
            new \Modules\Rental\Payment\PaymentSettings()
        );
        $this->documentService->markSent($contract->id, new \DateTimeImmutable());
    }

    private function postSignedCopy(int $bookingId, string $token, string $bytes): \Core\Http\Response
    {
        $temporary = (string) tempnam(sys_get_temp_dir(), 'copy-');
        file_put_contents($temporary, $bytes);
        $_FILES['signed_copy'] = [
            'name' => 'contrat-signe.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => $temporary,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($bytes),
        ];
        $body = ['_csrf_token' => CsrfGuard::generateToken()];
        $_POST = $body;

        return $this->controller->uploadSignedCopy(
            new Request('POST', '/locations/suivi/' . $bookingId . '/' . $token . '/contrat', [], $body, [], []),
            ['id' => (string) $bookingId, 'token' => $token]
        );
    }

    private static function jpeg(): string
    {
        $image = imagecreatetruecolor(600, 800);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    public function testTheContractCardAppearsOnceTheContractHasGone(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->assertStringNotContainsString('id="contrat"', $this->space($bookingId, $token));

        $this->sendTheContract($bookingId);
        $body = $this->space($bookingId, $token);

        $this->assertStringContainsString('id="contrat"', $body);
        $this->assertStringContainsString('Envoyer ma copie signée', $body);
        // A photo is enough, and the types say so — HEIC left out so an
        // iPhone converts its photo as it sends it.
        $this->assertStringContainsString('accept="application/pdf,image/jpeg,image/png,image/webp"', $body);
    }

    public function testARenterSendsTheirSignedCopyFromTheirPage(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);

        $response = $this->postSignedCopy($bookingId, $token, self::jpeg());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringEndsWith('#contrat', (string) $response->getHeaders()['Location']);
        $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
        $pending = $this->signedContractService->pendingCopy($bookingId);
        $this->assertNotNull($pending);
        $this->assertSame(\Modules\Rental\Document\DocumentType::SIGNED_COPY, $pending->type);
        $this->assertStringContainsString('est bien reçue', $this->space($bookingId, $token));
    }

    /**
     * #1538: two copies sent at the same instant both pass the check made
     * before the file is stored, and the second is refused under the
     * asset's lock. Its file — a signed contract listed nowhere — must not
     * stay on the disk. The race is reproduced by letting the first check
     * through, as the second request would have seen it.
     */
    public function testACopyRefusedUnderTheLockLeavesNoFileBehind(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $this->assertSame(302, $this->postSignedCopy($bookingId, $token, self::jpeg())->getStatusCode());
        $filesBefore = $this->bookingFileCount($bookingId);
        $diskBefore = $this->storedFileCount();

        $original = $this->signedContractService;
        $racing = new class extends \Modules\Rental\Service\RentalSignedContractService {
            public function __construct()
            {
            }

            public function whyNoCopy(
                \Modules\Rental\Booking\RentalBooking $booking,
                ?\Modules\Rental\Repository\RentalAsset $asset = null,
                ?\DateTimeImmutable $now = null
            ): ?string {
                // The check made before the upload, without a clock, as a
                // request that raced the first copy saw it.
                return $now === null ? null : parent::whyNoCopy($booking, $asset, $now);
            }
        };
        $properties = (new \ReflectionClass(\Modules\Rental\Service\RentalSignedContractService::class))
            ->getProperties();
        foreach ($properties as $property) {
            if (!$property->isStatic()) {
                $property->setValue($racing, $property->getValue($original));
            }
        }
        (new \ReflectionProperty(RentalRequestController::class, 'signedContractService'))
            ->setValue($this->controller, $racing);

        $this->postSignedCopy($bookingId, $token, self::jpeg());

        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame($filesBefore, $this->bookingFileCount($bookingId));
        $this->assertSame($diskBefore, $this->storedFileCount());
    }

    private function bookingFileCount(int $bookingId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM files WHERE owner_type = ? AND owner_id = ?');
        $stmt->execute([\Modules\Rental\Service\RentalDocumentService::OWNER_TYPE, $bookingId]);

        return (int) $stmt->fetchColumn();
    }

    private function storedFileCount(): int
    {
        $count = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storagePath, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $count += $file->isFile() ? 1 : 0;
        }

        return $count;
    }

    /**
     * A modification whose replacement contract went out (#927, chantier
     * §2.4): the page asks for the copy of THAT contract, takes it, and
     * says it is being checked — the booking's own dates unchanged.
     */
    public function testTheTrackingPageAsksForTheCopyOfTheReplacementContract(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        $asset = $this->trackedAsset();
        $terms = $this->modificationService->termsFor(
            $booking,
            $asset,
            $booking->arrivalDate,
            $booking->departureDate,
            ($booking->estimatedPersons ?? 10) + 2,
            null,
            null,
            null
        );
        $project = $this->modificationService
            ->saveProject($booking, $asset, null, $terms, null, new \DateTimeImmutable());

        // In preparation, the renter sees nothing of it.
        $this->assertStringNotContainsString(
            'data-replacement-sent',
            $this->space($bookingId, $token)
        );

        $this->assertTrue($this->modificationService->sendReplacementContract(
            $booking,
            $asset,
            $project->id,
            null,
            new \DateTimeImmutable()
        ));
        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('data-replacement-sent', $body);
        $this->assertStringContainsString('Envoyer ma copie signée', $body);

        $this->postSignedCopy($bookingId, $token, self::jpeg());
        $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('data-replacement-copy-received', $body);
        $this->assertSame(
            $booking->estimatedPersons,
            $this->bookingRepository->findById($bookingId)?->estimatedPersons
        );
    }

    /**
     * A booking whose contract was signed by both parties, then modified:
     * while the replacement is out, the contract in force stays the
     * renter's to download — it is the one that binds until the new one is
     * countersigned. And a replacement whose e-mail failed asks for no copy
     * at all: the page says it has not reached them yet.
     */
    public function testWhileAReplacementIsOutTheSignedContractStaysDownloadable(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $fileId = (new \Core\File\FileRepository($this->pdo))
            ->create(
                'rental/documents/signe.pdf',
                'contrat-signe.pdf',
                'application/pdf',
                10,
                'identified',
                'rental',
                null
            );
        (new \Modules\Rental\Repository\RentalDocumentRepository($this->pdo))->create(
            $bookingId,
            $fileId,
            \Modules\Rental\Document\DocumentType::SIGNED_CONTRACT,
            1,
            true,
            null,
            null
        );
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        $asset = $this->trackedAsset();
        $terms = $this->modificationService->termsFor(
            $booking,
            $asset,
            $booking->arrivalDate,
            $booking->departureDate,
            ($booking->estimatedPersons ?? 10) + 2,
            null,
            null,
            null
        );
        $project = $this->modificationService
            ->saveProject($booking, $asset, null, $terms, null, new \DateTimeImmutable());
        $this->assertTrue($this->modificationService->sendReplacementContract(
            $booking,
            $asset,
            $project->id,
            null,
            new \DateTimeImmutable()
        ));

        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('data-replacement-sent', $body);
        $this->assertStringContainsString('data-final-contract-in-force', $body);
        $this->assertStringContainsString('/' . $token . '/contrat-signe.pdf', $body);

        // The e-mail failed: frozen, never received.
        $this->pdo->prepare('UPDATE rental_documents SET sent_at = NULL WHERE modification_id = ?')
            ->execute([$project->id]);
        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('data-replacement-not-received', $body);
        $this->assertStringNotContainsString('Envoyer ma copie signée', $body);
        $this->assertStringContainsString('data-final-contract-in-force', $body);
    }

    /** Nothing lands on disk while no contract waits for a signature. */
    public function testACopyBeforeAnyContractIsRefusedAndNotStored(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->postSignedCopy($bookingId, $token, self::jpeg());

        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame([], glob($this->storagePath . '/rental/documents/*') ?: []);
    }

    /**
     * A file of a kind the copy cannot be: the upload's own French reason
     * is what the renter reads, on their page, and nothing is stored.
     */
    public function testACopyOfAKindThatIsNotAcceptedSaysWhyAndIsNotStored(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        \Core\Http\FlashMessage::get();
        $stored = glob($this->storagePath . '/rental/documents/*') ?: [];

        $response = $this->postSignedCopy($bookingId, $token, "J'ai bien signé le contrat.\n");

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringEndsWith('#contrat', (string) $response->getHeaders()['Location']);
        $this->assertSame(
            ['type' => 'error', 'message' => 'Type de fichier non autorisé (text/plain).'],
            \Core\Http\FlashMessage::get()
        );
        $this->assertNull($this->signedContractService->pendingCopy($bookingId));
        $this->assertSame(
            $stored,
            glob($this->storagePath . '/rental/documents/*') ?: [],
            'only the contract is on disk'
        );
    }

    /**
     * The one file a tracking token opens: the contract signed by both
     * parties, of THIS booking, and only once it exists.
     */
    public function testTheSignedContractDownloadsWithTheTokenAndOnlyOnceCountersigned(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $download = fn(string $withToken): \Core\Http\Response => $this->controller->downloadSignedContract(
            new Request('GET', '/locations/suivi/' . $bookingId . '/' . $withToken . '/contrat-signe.pdf', [], [], [], []),
            ['id' => (string) $bookingId, 'token' => $withToken]
        );

        $this->sendTheContract($bookingId);
        $this->assertSame(404, $download($token)->getStatusCode(), 'the unsigned contract is never served');

        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        $this->documentService->attachPdf(
            $booking,
            (string) (new \FPDF())->Output('S'),
            \Modules\Rental\Document\DocumentType::SIGNED_CONTRACT,
            'contrat-signe.pdf',
            true
        );

        $this->assertSame(404, $download(str_repeat('0', strlen($token)))->getStatusCode());
        $response = $download($token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('noindex', $response->getHeaders()['X-Robots-Tag'] ?? null, 'SECURITY.md §6: a capability URL is never indexed');
        $this->assertStringStartsWith('%PDF-', (string) $response->getBody());
        $this->assertStringContainsString('Télécharger le contrat signé', $this->space($bookingId, $token));
    }

    // ── The contract box in the exceptional cases (#1966, lot A) ────────

    /** The page's text with its whitespace folded, as a reader reads it. */
    private function trackedText(int $bookingId, string $token): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->space($bookingId, $token));
    }

    /** A contract signed by both parties on file, its e-mail sent or not. */
    private function countersignedContract(int $bookingId, bool $mailed): void
    {
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        $final = $this->documentService->attachPdf(
            $booking,
            (string) (new \FPDF())->Output('S'),
            \Modules\Rental\Document\DocumentType::SIGNED_CONTRACT,
            'contrat-signe.pdf',
            true
        );
        if ($mailed) {
            $this->documentService->markSent($final->id, new \DateTimeImmutable());
        }
    }

    /**
     * A copy received holds the dates firmly (C4): neither the next step
     * nor the contract box announces a deadline any more, whatever
     * `hold_until` still says.
     */
    public function testACopyReceivedAnnouncesNoDeadline(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $this->assertNotNull($this->bookingRepository->findById($bookingId)?->holdUntil);
        $this->postSignedCopy($bookingId, $token, self::jpeg());
        \Core\Http\FlashMessage::get();

        $page = str_replace('&#039;', "'", $this->trackedText($bookingId, $token));

        $this->assertStringContainsString('Votre copie signée est bien reçue', $page);
        $this->assertStringNotContainsString("jusqu'au", $page);
    }

    /**
     * A hold that lapsed, the expiry task not run yet (N11): the box still
     * takes the copy — nobody took the dates — but promises no date.
     */
    public function testALapsedHoldIsNotPromisedInTheContractBox(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $this->bookingRepository->setHold($bookingId, new \DateTimeImmutable('-1 hour'), HoldOrigin::AUTOMATIC);

        $page = $this->trackedText($bookingId, $token);

        $this->assertStringContainsString('Envoyer ma copie signée', $page);
        $this->assertStringNotContainsString('restent bloquées', $page);
        $this->assertStringNotContainsString('réservées jusqu', $page);
    }

    /**
     * Its hold lapsed and somebody else took the week (S6): the page reads
     * the asset as the upload does, so it invites no copy it would refuse,
     * and says why instead.
     */
    public function testThePageInvitesNoCopyTheUploadWouldRefuse(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $this->bookingRepository->setHold($bookingId, new \DateTimeImmutable('-1 hour'), HoldOrigin::AUTOMATIC);
        $this->assertSame(302, $this->submit($this->validBody(['email' => 'autre@example.be']))->getStatusCode());

        $page = $this->trackedText($bookingId, $token);

        $this->assertStringContainsString(
            \Modules\Rental\Service\RentalSignedContractService::DATES_NO_LONGER_HELD,
            str_replace('&#039;', "'", $page)
        );
        $this->assertStringNotContainsString('Envoyer ma copie signée', $page);
        $this->assertStringNotContainsString('Déposer ma copie signée', $page);
    }

    /**
     * Countersigned, its e-mail failed (C6): the page no longer says it was
     * received by e-mail, and offers it here. Once it left, it says so.
     */
    public function testTheFinalContractSentenceFollowsItsEmail(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $this->countersignedContract($bookingId, false);

        $page = str_replace('&#039;', "'", $this->trackedText($bookingId, $token));
        $this->assertStringContainsString("Téléchargez-le ici : nous n'avons pas pu vous l'envoyer par e-mail.", $page);
        $this->assertStringNotContainsString("Vous l'avez reçu par e-mail", $page);

        $this->countersignedContract($bookingId, true);
        $page = str_replace('&#039;', "'", $this->trackedText($bookingId, $token));
        $this->assertStringContainsString("Vous l'avez reçu par e-mail", $page);
    }

    /**
     * Cancelled with a copy still waiting (C7), or with none (N12): the box
     * is never empty and promises neither a check nor a countersignature.
     */
    public function testAnAbandonedBookingsContractBoxPromisesNothing(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $this->bookingRepository->setStatus($bookingId, BookingStatus::CANCELLED, new \DateTimeImmutable());

        $page = str_replace('&#039;', "'", $this->trackedText($bookingId, $token));
        $this->assertStringContainsString(
            "Cette réservation est annulée : aucun contrat n'attend votre signature ni notre vérification.",
            $page
        );
        $this->assertStringNotContainsString('Envoyer ma copie signée', $page);

        $this->bookingRepository->setStatus($bookingId, BookingStatus::CONTRACT_SENT, new \DateTimeImmutable());
        $this->postSignedCopy($bookingId, $token, self::jpeg());
        \Core\Http\FlashMessage::get();
        $this->assertNotNull($this->signedContractService->pendingCopy($bookingId));
        $this->bookingRepository->setStatus($bookingId, BookingStatus::EXPIRED, new \DateTimeImmutable());

        $page = str_replace('&#039;', "'", $this->trackedText($bookingId, $token));
        $this->assertStringContainsString('Cette demande a expiré : aucun contrat', $page);
        $this->assertStringNotContainsString('Nous la vérifions', $page);
        $this->assertStringNotContainsString('vérifions votre copie', $page);
    }

    /**
     * A contract signed by both parties stays the renter's after the
     * booking is abandoned (3.1, #927): offered on the page, and served.
     */
    public function testAnAbandonedBookingsSignedContractStaysDownloadable(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $this->countersignedContract($bookingId, true);
        $this->bookingRepository->setStatus($bookingId, BookingStatus::CANCELLED, new \DateTimeImmutable());

        $page = $this->trackedText($bookingId, $token);

        $this->assertStringContainsString('reste téléchargeable ici', $page);
        $this->assertStringContainsString('/' . $token . '/contrat-signe.pdf', $page);
        $this->assertSame(200, $this->controller->downloadSignedContract(
            new Request('GET', '/locations/suivi/' . $bookingId . '/' . $token . '/contrat-signe.pdf', [], [], [], []),
            ['id' => (string) $bookingId, 'token' => $token]
        )->getStatusCode());
    }

    /**
     * The contract to sign, as sent (#1945): nothing before it goes, then
     * a button before the copy form that downloads exactly the file sent —
     * still that one once a newer draft is generated — while a copy is due,
     * received or refused, behind the token alone.
     */
    public function testTheContractToSignDownloadsAsSentWhileACopyIsDue(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();

        $this->assertSame(404, $this->downloadSent($bookingId, $token)->getStatusCode(), 'nothing sent yet');
        $this->assertStringNotContainsString('data-contract-to-sign', $this->space($bookingId, $token));

        $this->sendTheContract($bookingId);
        $sent = $this->signedContractService->sentContract($bookingId);
        $this->assertNotNull($sent);
        $sentBytes = (string) file_get_contents((string) $this->documentService->readablePath($sent));
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        $draft = $this->documentService->generate(
            $booking,
            $this->trackedAsset(),
            \Modules\Rental\Document\DocumentType::CONTRACT,
            new \Modules\Rental\Payment\PaymentSettings()
        );
        $this->assertGreaterThan($sent->version, $draft->version);

        $body = $this->space($bookingId, $token);
        $button = strpos($body, 'data-contract-to-sign');
        $this->assertNotFalse($button);
        $this->assertStringContainsString('Télécharger le contrat (PDF)', $body);
        $this->assertLessThan((int) strpos($body, 'Envoyer ma copie signée'), $button, 'the button comes before the form');
        $this->assertLessThan((int) strpos($body, 'Imprimez-le, signez-le'), $button, 'and before the signing instructions');
        $this->assertStringContainsString('/' . $token . '/contrat.pdf', $body);

        $response = $this->downloadSent($bookingId, $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($sentBytes, (string) $response->getBody(), 'the file sent, not the newer draft');
        $headers = $response->getHeaders();
        $this->assertSame('application/pdf', $headers['Content-Type'] ?? null);
        $this->assertSame(
            'attachment; filename="contrat-' . $booking->reference . '-v' . $sent->version . '.pdf"',
            $headers['Content-Disposition'] ?? null
        );
        $this->assertSame('private, no-store', $headers['Cache-Control'] ?? null);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options'] ?? null);
        $this->assertSame('noindex', $headers['X-Robots-Tag'] ?? null);
        $this->assertSame(404, $this->downloadSent($bookingId, str_repeat('0', strlen($token)))->getStatusCode());
        $this->assertSame(404, $this->downloadSent($bookingId + 1000, $token)->getStatusCode());

        // A copy received: still the renter's to download while it is checked.
        $this->postSignedCopy($bookingId, $token, self::jpeg());
        $pending = $this->signedContractService->pendingCopy($bookingId);
        $this->assertNotNull($pending);
        $this->assertStringContainsString('data-contract-to-sign', $this->space($bookingId, $token));
        $this->assertSame($sentBytes, (string) $this->downloadSent($bookingId, $token)->getBody());

        // Refused: the same contract, to sign again.
        $this->assertTrue($this->signedContractService->refuseCopy(
            $booking,
            $this->trackedAsset(),
            $pending->id,
            'Page 2 manquante.',
            null,
            new \DateTimeImmutable()
        ));
        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('Page 2 manquante.', $body);
        $this->assertStringContainsString('data-contract-to-sign', $body);
        $this->assertSame($sentBytes, (string) $this->downloadSent($bookingId, $token)->getBody());
    }

    /**
     * Once signed by both parties, the page keeps offering that contract
     * alone: the one sent for signature is no longer served.
     */
    public function testTheContractToSignIsNoLongerServedOnceCountersigned(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        $this->documentService->attachPdf(
            $booking,
            (string) (new \FPDF())->Output('S'),
            \Modules\Rental\Document\DocumentType::SIGNED_CONTRACT,
            'contrat-signe.pdf',
            true
        );

        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('Télécharger le contrat signé', $body);
        $this->assertStringNotContainsString('data-contract-to-sign', $body);
        $this->assertSame(404, $this->downloadSent($bookingId, $token)->getStatusCode());
    }

    /**
     * A booking refused, cancelled or expired has nothing to sign: its
     * contract is not served, as before (#1945 widens nothing there). Nor
     * is a contract whose file is gone — and no other file in its place.
     */
    public function testNoContractToSignForAnAbandonedBookingOrAMissingFile(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $sent = $this->signedContractService->sentContract($bookingId);
        $this->assertNotNull($sent);
        $file = (new \Core\File\FileRepository($this->pdo))->findById($sent->fileId);
        $this->assertNotNull($file);
        $stored = $this->storagePath . '/' . $file->relativePath;
        $this->assertFileExists($stored);

        rename($stored, $stored . '.gone');
        $this->assertSame(404, $this->downloadSent($bookingId, $token)->getStatusCode(), 'its file gone: nothing else in its place');
        rename($stored . '.gone', $stored);
        $this->assertSame(200, $this->downloadSent($bookingId, $token)->getStatusCode());

        $this->bookingRepository->setStatus(
            $bookingId,
            \Modules\Rental\Booking\BookingStatus::CANCELLED,
            new \DateTimeImmutable()
        );
        $this->assertSame(404, $this->downloadSent($bookingId, $token)->getStatusCode());
        $this->assertStringNotContainsString('data-contract-to-sign', $this->space($bookingId, $token));
    }

    /**
     * A replacement contract out for signature (#927) is the one to
     * download — clearly the new one — while the contract in force stays
     * downloadable beside it; frozen but never received, it is offered by
     * neither the page nor the route.
     */
    public function testAReplacementContractIsTheOneToSignOnceItHasGone(): void
    {
        $this->createAsset();
        [$bookingId, $token] = $this->submitAndTrack();
        $this->sendTheContract($bookingId);
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);
        $this->documentService->attachPdf(
            $booking,
            (string) (new \FPDF())->Output('S'),
            \Modules\Rental\Document\DocumentType::SIGNED_CONTRACT,
            'contrat-signe.pdf',
            true
        );
        $asset = $this->trackedAsset();
        $terms = $this->modificationService->termsFor(
            $booking,
            $asset,
            $booking->arrivalDate,
            $booking->departureDate,
            ($booking->estimatedPersons ?? 10) + 2,
            null,
            null,
            null
        );
        $project = $this->modificationService
            ->saveProject($booking, $asset, null, $terms, null, new \DateTimeImmutable());
        $this->assertSame(404, $this->downloadSent($bookingId, $token)->getStatusCode(), 'a project in preparation is the unit\'s');
        $this->assertTrue($this->modificationService->sendReplacementContract(
            $booking,
            $asset,
            $project->id,
            null,
            new \DateTimeImmutable()
        ));
        $replacement = $this->signedContractService->replacement($bookingId)?->contract;
        $this->assertNotNull($replacement);

        $body = $this->space($bookingId, $token);
        $this->assertStringContainsString('Télécharger le nouveau contrat (PDF)', $body);
        $this->assertStringContainsString('data-final-contract-in-force', $body);
        $this->assertStringContainsString('/' . $token . '/contrat-signe.pdf', $body);
        $response = $this->downloadSent($bookingId, $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            (string) file_get_contents((string) $this->documentService->readablePath($replacement)),
            (string) $response->getBody()
        );
        $this->assertStringContainsString(
            '-v' . $replacement->version . '.pdf',
            (string) ($response->getHeaders()['Content-Disposition'] ?? '')
        );

        // Frozen, never received: nothing to sign is offered.
        $this->pdo->prepare('UPDATE rental_documents SET sent_at = NULL WHERE modification_id = ?')
            ->execute([$project->id]);
        $body = $this->space($bookingId, $token);
        $this->assertStringNotContainsString('data-contract-to-sign', $body);
        $this->assertStringContainsString('data-final-contract-in-force', $body);
        $this->assertSame(404, $this->downloadSent($bookingId, $token)->getStatusCode());
    }

    private function downloadSent(int $bookingId, string $token): \Core\Http\Response
    {
        return $this->controller->downloadSentContract(
            new Request('GET', '/locations/suivi/' . $bookingId . '/' . $token . '/contrat.pdf', [], [], [], []),
            ['id' => (string) $bookingId, 'token' => $token]
        );
    }

    /**
     * A signed-in account skips the barriers, but not its own ceiling
     * (issue #1536): past it the request is refused with a French message
     * and nothing is recorded, so no acknowledgement leaves.
     */
    public function testASignedInAccountPastItsCeilingIsRefusedAndNothingIsSent(): void
    {
        $this->createAsset();
        AuthSession::login(1, 'chief@test.be', 'chief');
        $this->twig->addGlobal('is_authenticated', true);
        $accountHash = $this->encryption->blindIndex('1', 'human_check_account');
        $insert = $this->pdo->prepare(
            'INSERT INTO human_check_rate_limits (ip_hash, form_key, created_at) VALUES (?, ?, ?)'
        );
        for ($i = 0; $i < RentalRequestController::MAX_REQUESTS_PER_ACCOUNT_PER_HOUR; $i++) {
            $insert->execute([$accountHash, 'rental_request', date('Y-m-d H:i:s')]);
        }

        $response = $this->submit($this->validBody(withHumanCheck: false));

        $this->assertSame(0, $this->bookingCount());
        $this->assertStringContainsString(
            'Trop de demandes envoyées depuis votre compte cette dernière heure.',
            html_entity_decode((string) $response->getBody(), ENT_QUOTES)
        );
    }
}
