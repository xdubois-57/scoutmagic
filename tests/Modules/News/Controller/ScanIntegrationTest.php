<?php

declare(strict_types=1);

namespace Tests\Modules\News\Controller;

use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Pdf\DocumentPdfService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\TwigFactory;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\News\Controller\ScanController;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormField;
use Modules\News\Repository\FormFieldRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\ArticleService;
use Modules\News\Service\FormService;
use Modules\News\Service\ScanService;
use Modules\News\Service\TicketService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\News\NewsTestHelper;
use Twig\Environment;

/**
 * The door screen, through the REAL templates — so a Twig runtime error
 * fails here rather than in a parish hall at seven in the evening.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ScanIntegrationTest extends TestCase
{
    private \PDO $pdo;
    private Environment $twig;
    private ArticleRepository $articles;
    private FormRepository $forms;
    private FormFieldRepository $fields;
    private FormResponseRepository $responses;
    private TicketService $tickets;
    private ArticleService $articleService;
    private FormService $formService;
    private JournalService $journalService;
    private int $accountId;
    /** The IBAN account 7 carries in the payment tests; null: none configured. */
    private ?string $ibanOfAccount7 = 'BE68539007547034';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        NewsTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->articles = new ArticleRepository($this->pdo);
        $this->forms = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $this->responses = new FormResponseRepository($this->pdo, $encryption);
        $this->tickets = new TicketService($this->responses);
        $this->journalService = new JournalService(new JournalRepository($this->pdo));

        $editableContentService = new EditableContentService(new EditableContentRepository($this->pdo));
        $shortUrlService = new ShortUrlService(new ShortUrlRepository($this->pdo, $encryption));
        $this->articleService = new ArticleService($this->articles, $this->forms, $editableContentService, $shortUrlService, new \Core\File\FileRepository($this->pdo));
        $this->formService = new FormService($this->forms, $this->fields, $this->articleService, $this->responses);

        $this->twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['news' => dirname(__DIR__, 4) . '/modules/news/views']
        );
        $this->twig->addGlobal('site_name', 'Test Unit');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_role', 'chief');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([$encryption->encrypt('chief@test.com', 'user_accounts.email'), $encryption->blindIndex('chief@test.com', 'email')]);
        $this->accountId = (int) $this->pdo->lastInsertId();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login($this->accountId, 'chief@test.com', 'chief');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    private function controller(
        ?ExpectedReceivableInterface $receivables = null,
        ?\Modules\News\Service\ResponseService $responseService = null
    ): ScanController {
        return new ScanController(
            $this->twig,
            $this->articleService,
            $this->formService,
            new ScanService(
                $this->forms, $this->fields, $this->responses, $this->articles, $this->tickets,
                $receivables,
                // The same concrete service that writes the transfer
                // payload for the e-mail reads one back for the door.
                new \Modules\Finance\Service\SepaQrCodeService()
            ),
            $this->tickets,
            new DocumentPdfService(),
            $this->journalService,
            'Test Unit',
            $responseService
        );
    }

    /** @return array{0: int, 1: int} article id, form id */
    private function event(
        string $title,
        bool $issuesTicket = true,
        ?string $eventDate = null,
        string $responseRoleMin = 'chief',
        string $visibility = Article::VISIBILITY_PUBLIC
    ): array {
        $articleId = NewsTestHelper::publish($this->pdo, $this->articles->create($title, $visibility, true, null, null, $this->accountId));
        $formId = $this->forms->create(
            $articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED,
            null, null, false, $responseRoleMin, null, null, $issuesTicket, $eventDate, null
        );

        return [$articleId, $formId];
    }

    /**
     * #1933. The form's floor alone is `chief`, but the article is
     * reserved to the Staff d'U: an animateur who cannot open the article
     * cannot reach its door either, nor see it named in the picker.
     */
    public function testAnEventOfAnArticleReservedToTheUnitChiefIsClosedToASectionChief(): void
    {
        [, $formId] = $this->event('Souper du staff', true, null, 'chief', Article::VISIBILITY_ADMIN);
        $this->booking($formId, 'Chamois', 'chamois@test.com');

        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $this->assertSame(404, $this->controller()->event(
            new Request('GET', '/news/scan/' . $formId, [], [], [], []),
            ['form_id' => (string) $formId]
        )->getStatusCode());
        $lookup = $this->controller()->lookup(
            new Request('GET', '/news/scan/' . $formId . '/lookup', ['q' => 'Chamois'], [], [], []),
            ['form_id' => (string) $formId]
        );
        $this->assertSame(404, $lookup->getStatusCode());
        $this->assertStringNotContainsString('Chamois', $lookup->getBody());

        // 200, not a redirect: the picker, with only one event to offer,
        // would otherwise send this session straight to it.
        $index = $this->controller()->index(new Request('GET', '/news/scan', [], [], [], []), []);
        $this->assertSame(200, $index->getStatusCode());
        $this->assertStringNotContainsString('Souper du staff', $index->getBody());

        // The Staff d'U still holds the door.
        AuthSession::login($this->accountId, 'chief@test.com', 'admin');
        $this->assertSame(200, $this->controller()->event(
            new Request('GET', '/news/scan/' . $formId, [], [], [], []),
            ['form_id' => (string) $formId]
        )->getStatusCode());
    }

    /**
     * #220. `response_role_min` is the form's own rule about who may read
     * its responses, and the door reads exactly those — the printable list
     * of who is expected, a search returning a totem and a payment state,
     * and the write that marks a ticket used. The page that lists the
     * responses applied it; the scanner did not.
     */
    public function testAnEventReservedForTheUnitChiefIsClosedToASectionChief(): void
    {
        [, $formId] = $this->event('Weekend de staff', true, null, 'admin');
        $this->booking($formId, 'Chamois', 'chamois@test.com');

        AuthSession::login($this->accountId, 'chief@test.com', 'chief');

        $this->assertSame(404, $this->controller()->event(
            new Request('GET', '/news/scan/' . $formId, [], [], [], []),
            ['form_id' => (string) $formId]
        )->getStatusCode());

        $lookup = $this->controller()->lookup(
            new Request('GET', '/news/scan/' . $formId . '/lookup', ['q' => 'Chamois'], [], [], []),
            ['form_id' => (string) $formId]
        );
        $this->assertSame(404, $lookup->getStatusCode());
        $this->assertStringNotContainsString('Chamois', $lookup->getBody());

        $this->assertSame(404, $this->controller()->printableList(
            new Request('GET', '/news/scan/' . $formId . '/liste', [], [], [], []),
            ['form_id' => (string) $formId]
        )->getStatusCode());

        // And the picker does not even name it: an event this session
        // cannot open must not be advertised, seat count included.
        $index = $this->controller()->index(new Request('GET', '/news/scan', [], [], [], []), []);
        $this->assertStringNotContainsString('Weekend de staff', $index->getBody());
    }

    private function booking(int $formId, string $name, string $email, int $adults = 1): int
    {
        $nameField = $this->fields->findByFormId($formId)[0] ?? null;
        if ($nameField === null) {
            $this->fields->create($formId, 0, FormField::TYPE_SHORT_TEXT, 'Nom', true, null, null, null, null, null);
            $this->fields->create($formId, 1, FormField::TYPE_NUMBER, 'Repas adulte', false, null, null, 100, 15.0, null);
            $nameField = $this->fields->findByFormId($formId)[0];
        }
        $quantityField = $this->fields->findByFormId($formId)[1];

        $id = $this->responses->create($formId, null, null, $email, [
            $nameField->id => $name,
            $quantityField->id => (string) $adults,
        ], null, null);
        $this->tickets->issueFor($this->responses->findById($id));

        return $id;
    }

    // --- The generic page ---

    public function testTheGenericPageRedirectsStraightThroughWithASingleEvent(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $this->booking($formId, 'Roskam', 'a@test.com');

        $response = $this->controller()->index(new Request('GET', '/news/scan', [], [], [], []), []);

        // A unit running one dinner a year should not have to pick it out
        // of a list of one.
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/news/scan/' . $formId, $response->getHeaders()['Location'] ?? null);
    }

    public function testTheGenericPageListsTheEventsWhenThereAreSeveral(): void
    {
        [, $first] = $this->event('Souper spaghetti');
        [, $second] = $this->event('Marché de Noël');
        $this->booking($first, 'Roskam', 'a@test.com');
        $this->booking($second, 'Delvaux', 'b@test.com');

        $body = $this->controller()->index(new Request('GET', '/news/scan', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('/news/scan/' . $first, $body);
        $this->assertStringContainsString('/news/scan/' . $second, $body);
    }

    public function testTheGenericPageSaysSoWhenThereIsNothingToControl(): void
    {
        $this->event('Réunion de section', false);

        $body = $this->controller()->index(new Request('GET', '/news/scan', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Aucun évènement à contrôler', $body);
    }

    public function testTheEventSearchAnswersJson(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $this->booking($formId, 'Roskam', 'a@test.com');

        $response = $this->controller()->searchEvents(new Request('GET', '/news/scan/events', ['q' => 'spag'], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertSame($formId, $data['events'][0]['form_id']);
    }

    // --- The door itself ---

    public function testTheDoorScreenRendersWithItsCountersAndItsOfflineWarning(): void
    {
        [, $formId] = $this->event('Souper spaghetti', true, '2026-03-14');
        $this->booking($formId, 'Roskam', 'a@test.com', 4);
        $this->booking($formId, 'Delvaux', 'b@test.com', 2);

        $body = $this->controller()->event(
            new Request('GET', '/news/scan/' . $formId, [], [], [], []),
            ['form_id' => (string) $formId]
        )->getBody();

        $this->assertStringContainsString('data-sold="6"', $body);
        $this->assertStringContainsString('data-entered="0"', $body);
        // Said on screen rather than discovered in front of a queue.
        $this->assertStringContainsString('Une connexion est nécessaire', $body);
        // The manual entry is never folded behind an « autres options ».
        $this->assertStringContainsString('Référence, nom ou adresse e-mail', $body);
    }

    public function testOnlyTheDoorScreenOpensTheCamera(): void
    {
        [, $formId] = $this->event('Souper spaghetti', true, '2026-03-14');
        $request = new Request('GET', '/news/scan/' . $formId, [], [], [], []);

        $door = $this->controller()->event($request, ['form_id' => (string) $formId]);
        $this->assertSame('camera=(self), microphone=(), geolocation=()', $door->getSecurityHeaders()['Permissions-Policy']);

        // The rest of the scanner keeps the site-wide policy.
        $index = $this->controller()->index($request, []);
        $this->assertSame('camera=(), microphone=(), geolocation=()', $index->getSecurityHeaders()['Permissions-Policy']);
    }

    public function testAFormThatIssuesNoTicketHasNoDoorToHold(): void
    {
        [, $formId] = $this->event('Réunion de section', false);

        $response = $this->controller()->event(
            new Request('GET', '/news/scan/' . $formId, [], [], [], []),
            ['form_id' => (string) $formId]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    // --- The lookup ---

    private function lookup(int $formId, array $query, ?ExpectedReceivableInterface $receivables = null): array
    {
        $response = $this->controller($receivables)->lookup(
            new Request('GET', '/news/scan/' . $formId . '/lookup', $query, [], [], []),
            ['form_id' => (string) $formId]
        );

        return json_decode($response->getBody(), true);
    }

    public function testAReferenceResolvesToItsVerdict(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $responseId = $this->booking($formId, 'Roskam', 'a@test.com', 2);
        $reference = TicketService::format((string) $this->responses->findById($responseId)?->ticketReference);

        $data = $this->lookup($formId, ['q' => $reference]);

        $this->assertSame('valid', $data['verdict']['status']);
        $this->assertSame('Roskam', $data['verdict']['holder']);
        $this->assertSame($reference, $data['verdict']['reference']);
        $this->assertSame(2, $data['verdict']['seat_total']);
    }

    public function testATicketOfAnotherEventIsNamedRatherThanCalledUnknown(): void
    {
        [, $tonight] = $this->event('Souper spaghetti');
        [, $december] = $this->event('Marché de Noël', true, '2026-12-08');
        $this->booking($tonight, 'Roskam', 'a@test.com');
        $responseId = $this->booking($december, 'Delvaux', 'b@test.com');
        $reference = (string) $this->responses->findById($responseId)?->ticketReference;

        $data = $this->lookup($tonight, ['q' => $reference]);

        $this->assertSame('other_event', $data['verdict']['status']);
        $this->assertSame('Marché de Noël', $data['verdict']['article_title']);
    }

    /**
     * PR #1637 review: the reference is resolved site-wide, and an
     * intendant holding the door of an « intendant » evening must not read
     * the holder, seats or payment of a `chief` evening by scanning its
     * ticket. The other evening is named, and that is all the answer says.
     */
    public function testATicketOfAnotherEventCarriesNoneOfItsBookingDetails(): void
    {
        [, $tonight] = $this->event('Souper spaghetti', true, null, 'intendant');
        [, $staff] = $this->event('Weekend de staff', true, '2026-12-08');
        $this->booking($tonight, 'Roskam', 'a@test.com');
        $responseId = $this->booking($staff, 'Delvaux', 'b@test.com', 3);
        $reference = (string) $this->responses->findById($responseId)?->ticketReference;
        AuthSession::login($this->accountId, 'chief@test.com', 'intendant');

        $response = $this->controller()->lookup(
            new Request('GET', '/news/scan/' . $tonight . '/lookup', ['q' => $reference], [], [], []),
            ['form_id' => (string) $tonight]
        );
        $verdict = json_decode($response->getBody(), true)['verdict'];

        $this->assertSame('other_event', $verdict['status']);
        $this->assertSame('Weekend de staff', $verdict['article_title']);
        $this->assertNull($verdict['holder']);
        $this->assertNull($verdict['response_id']);
        $this->assertNull($verdict['reference']);
        $this->assertNull($verdict['payment']);
        $this->assertSame([], $verdict['seats']);
        $this->assertSame(0, $verdict['seat_total']);
        $this->assertStringNotContainsString('Delvaux', $response->getBody());
    }

    public function testANameMatchingSeveralPeopleAnswersAListToChooseFrom(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $this->booking($formId, 'Famille Roskam', 'a@test.com');
        $this->booking($formId, 'Famille Delvaux', 'b@test.com');

        $data = $this->lookup($formId, ['q' => 'famille']);

        $this->assertNull($data['verdict']);
        $this->assertCount(2, $data['matches']);
    }

    public function testASingleNameMatchGoesStraightToItsVerdict(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $this->booking($formId, 'Roskam', 'a@test.com');
        $this->booking($formId, 'Delvaux', 'b@test.com');

        $data = $this->lookup($formId, ['q' => 'roskam']);

        $this->assertSame('valid', $data['verdict']['status']);
        $this->assertSame([], $data['matches']);
    }

    public function testPickingAMatchOfAnotherEventIsRefused(): void
    {
        // A write must never be steerable onto another evening's booking by
        // editing an id in a query string.
        [, $tonight] = $this->event('Souper spaghetti');
        [, $december] = $this->event('Marché de Noël');
        $this->booking($tonight, 'Roskam', 'a@test.com');
        $foreign = $this->booking($december, 'Delvaux', 'b@test.com');

        $data = $this->lookup($tonight, ['response_id' => (string) $foreign]);

        $this->assertSame('not_found', $data['verdict']['status']);
    }

    public function testAnEmptyQueryAnswersNothingAtAll(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $this->booking($formId, 'Roskam', 'a@test.com');

        $data = $this->lookup($formId, ['q' => '  ']);

        $this->assertNull($data['verdict']);
        $this->assertSame([], $data['matches']);
    }

    // --- The one write ---

    /**
     * `Request::getRawBody()` reads `php://input`, which a test cannot
     * set, so the body is stubbed — the same shape every other JSON
     * endpoint's tests use in this codebase.
     */
    private function jsonRequest(string $path, array $payload): Request
    {
        $request = new RequestWithInput('POST', $path, [], $payload, [], [], (string) json_encode($payload));

        return $request;
    }

    private function validate(int $formId, int $responseId, bool $used, ?ExpectedReceivableInterface $receivables = null): array
    {
        $payload = [
            'response_id' => $responseId,
            'used' => $used ? '1' : '0',
            '_csrf_token' => CsrfGuard::generateToken(),
        ];
        $request = $this->jsonRequest('/news/scan/' . $formId . '/validate', $payload);

        return json_decode($this->controller($receivables)->validate($request, ['form_id' => (string) $formId])->getBody(), true);
    }

    public function testValidatingMarksTheEntryAndRefreshesTheCounters(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $responseId = $this->booking($formId, 'Roskam', 'a@test.com', 4);
        $this->booking($formId, 'Delvaux', 'b@test.com', 2);

        $data = $this->validate($formId, $responseId, true);

        $this->assertTrue($data['success']);
        $this->assertSame('used', $data['verdict']['status']);
        $this->assertSame(4, $data['counters']['entered']);
        $this->assertSame(2, $data['counters']['expected']);
        $this->assertNotNull($this->responses->findById($responseId)?->ticketUsedAt);
    }

    public function testValidatingNeverTouchesTheReceivable(): void
    {
        // Paying and coming in are two distinct facts. No extra
        // confirmation is asked for on an unpaid ticket either: it would
        // slow the door at the exact moment it must not.
        [, $formId] = $this->event('Souper spaghetti');
        $this->booking($formId, 'Roskam', 'a@test.com');
        $responseId = $this->responses->create($formId, null, null, 'c@test.com', [], '+++123/4567/89412+++', 55);
        $this->tickets->issueFor($this->responses->findById($responseId));

        $receivables = $this->createMock(ExpectedReceivableInterface::class);
        $receivables->method('getReceivableStatus')
            ->willReturn(['amount_due' => 3000, 'amount_received' => 0, 'status' => 'unpaid']);
        $receivables->expects($this->never())->method('updateReceivableAmount');
        $receivables->expects($this->never())->method('deleteReceivablesForSource');

        $data = $this->validate($formId, $responseId, true, $receivables);

        $this->assertSame('used', $data['verdict']['status']);
        $this->assertSame('unpaid', $data['verdict']['payment']['status']);
        $after = $this->responses->findById($responseId);
        $this->assertSame(55, $after?->receivableId);
        $this->assertSame('+++123/4567/89412+++', $after?->structuredCommunication);
    }

    public function testUnmarkingTakesTheEntryBack(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $responseId = $this->booking($formId, 'Roskam', 'a@test.com');
        $this->validate($formId, $responseId, true);

        $data = $this->validate($formId, $responseId, false);

        // A scan by mistake, a validation made too early.
        $this->assertSame('valid', $data['verdict']['status']);
        $this->assertNull($this->responses->findById($responseId)?->ticketUsedAt);
    }

    public function testValidatingAnotherEventsBookingIsRefused(): void
    {
        [, $tonight] = $this->event('Souper spaghetti');
        [, $december] = $this->event('Marché de Noël');
        $this->booking($tonight, 'Roskam', 'a@test.com');
        $foreign = $this->booking($december, 'Delvaux', 'b@test.com');

        $data = $this->validate($tonight, $foreign, true);

        $this->assertFalse($data['success']);
        $this->assertNull($this->responses->findById($foreign)?->ticketUsedAt);
    }

    public function testValidatingWithoutACsrfTokenIsRefused(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $responseId = $this->booking($formId, 'Roskam', 'a@test.com');

        $request = $this->jsonRequest('/news/scan/' . $formId . '/validate', ['response_id' => $responseId]);
        $response = $this->controller()->validate($request, ['form_id' => (string) $formId]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull($this->responses->findById($responseId)?->ticketUsedAt);
    }

    public function testTheJournalNamesIdentifiersAndNoPersonalData(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $responseId = $this->booking($formId, 'Roskam', 'famille@example.be');

        $this->validate($formId, $responseId, true);

        $rows = $this->pdo->query('SELECT * FROM event_log ORDER BY id DESC')->fetchAll(\PDO::FETCH_ASSOC);
        $entry = $rows[0];

        $this->assertSame('ticket_validated', $entry['event_type']);
        $encoded = json_encode($entry, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Roskam', (string) $encoded);
        $this->assertStringNotContainsString('famille@example.be', (string) $encoded);
    }

    // --- The printable fallback ---

    public function testThePrintableListIsAPdf(): void
    {
        [, $formId] = $this->event('Souper spaghetti', true, '2026-03-14');
        $this->booking($formId, 'Roskam', 'a@test.com', 2);

        $response = $this->controller()->printableList(
            new Request('GET', '/news/scan/' . $formId . '/liste', [], [], [], []),
            ['form_id' => (string) $formId]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('%PDF-', $response->getBody());
        $this->assertSame('application/pdf', $response->getHeaders()['Content-Type'] ?? null);
    }

    // --- IT-04: the scanner accepts two forms ---

    public function testScanningTheTransferCodeAnswersTheTicketAllTheSame(): void
    {
        // Two codes travel in one e-mail. Somebody holds out the wrong
        // one, and the door answers the right ticket rather than an
        // error — which is what allows the payment instructions to be in
        // that e-mail at all.
        [, $formId] = $this->event('Souper spaghetti');
        $this->booking($formId, 'Roskam', 'a@test.com');
        $responseId = $this->responses->create($formId, null, null, 'c@test.com', [], '+++123/4567/89412+++', 55);
        $this->tickets->issueFor($this->responses->findById($responseId));

        $payload = \Modules\Finance\Service\EpcPayload::build(
            'Unité SV025', 'BE71096123456769', null, 4600, '+++123/4567/89412+++'
        );
        $data = $this->lookup($formId, ['q' => $payload]);

        $this->assertSame('valid', $data['verdict']['status']);
        $this->assertSame($responseId, $data['verdict']['response_id']);
    }

    public function testTheDoorScreenLoadsTheVendoredReaderAndNothingElseDoes(): void
    {
        [, $formId] = $this->event('Souper spaghetti');
        $this->booking($formId, 'Roskam', 'a@test.com');

        $body = $this->controller()->event(
            new Request('GET', '/news/scan/' . $formId, [], [], [], []),
            ['form_id' => (string) $formId]
        )->getBody();

        // 375 kB, on this page and nowhere else: every other page of the
        // site has no camera.
        $this->assertStringContainsString('/assets/vendor/html5-qrcode/html5-qrcode.min.js', $body);
        $this->assertStringContainsString('/assets/js/news-scan-reader.js', $body);
        // And the manual field stays visible, never folded behind the
        // camera: the scan is the comfort, the validation is the feature.
        $this->assertStringContainsString('id="news-scan-query"', $body);
    }

    // --- « Faire payer maintenant » (issue #1621) ---

    /**
     * A ticketed, paying event: account 7 on the form, and one booking
     * whose receivable 55 still asks for 46 € with 4 € already in.
     *
     * @return array{0: int, 1: int} form id, response id
     */
    private function payingBooking(string $responseRoleMin = 'chief'): array
    {
        [, $formId] = $this->event('Souper spaghetti', true, '2026-03-14', $responseRoleMin);
        $responseId = $this->booking($formId, 'Roskam', 'a@test.com', 3);
        $this->pdo->exec('UPDATE news_forms SET finance_account_id = 7, finance_category_id = 9 WHERE id = ' . $formId);
        $this->pdo->exec(
            "UPDATE news_form_responses SET receivable_id = 55, structured_communication = '+++100/0000/00034+++'"
            . ' WHERE id = ' . $responseId
        );

        return [$formId, $responseId];
    }

    /** What finance answers for receivable 55, through its Api\ only. */
    private function receivables(int $remainingCents = 4600): ExpectedReceivableInterface
    {
        $receivables = $this->createStub(ExpectedReceivableInterface::class);
        $receivables->method('getReceivableStanding')->willReturnCallback(
            static fn(string $source, int $id): ?\Modules\Finance\Api\ReceivableStanding
                => $source === 'news' && $id === 55
                ? new \Modules\Finance\Api\ReceivableStanding(
                    5000,
                    5000 - $remainingCents,
                    0,
                    0,
                    $remainingCents,
                    $remainingCents > 0 ? 'partial' : 'paid'
                )
                : null
        );
        $receivables->method('getReceivableStatus')->willReturn(
            ['amount_due' => 5000, 'amount_received' => 5000 - $remainingCents, 'status' => 'partial']
        );

        return $receivables;
    }

    private function responseService(ExpectedReceivableInterface $receivables): \Modules\News\Service\ResponseService
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = \Core\Database\Connection::withPdo($this->pdo);
        $account = $this->createStub(\Modules\Finance\Api\FinanceAccountInterface::class);
        $account->method('getConfiguredAccounts')->willReturn([
            [
                'id' => 7,
                'name' => 'Compte',
                'iban' => $this->ibanOfAccount7,
                'holder_name' => 'Unité Test',
                'section_id' => null,
            ],
        ]);
        $qr = $this->createStub(\Modules\Finance\Api\SepaQrCodeInterface::class);
        $qr->method('generatePng')->willReturn('png');

        return new \Modules\News\Service\ResponseService(
            $this->responses,
            new \Core\Security\RoleResolver(new \Core\Import\MemberYearRepository($this->pdo), $encryption, $this->pdo),
            new \Core\Member\SectionService(
                new \Core\Member\Repository\SectionRepository($connection),
                new \Core\Member\Repository\MemberProfileRepository($connection, $encryption)
            ),
            $this->createStub(\Core\Mail\MailService::class),
            \Tests\Core\Mail\Template\EmailTemplateRendererFactory::shippedOnlyForModule($this->twig, 'news'),
            new ShortUrlService(new ShortUrlRepository($this->pdo, $encryption)),
            'https://example.com',
            'Test Unit',
            $this->createStub(\Modules\Finance\Api\StructuredCommunicationInterface::class),
            $receivables,
            $qr,
            $account
        );
    }

    private function payment(
        int $formId,
        int $responseId,
        ?ExpectedReceivableInterface $receivables = null
    ): \Core\Http\Response {
        $receivables ??= $this->receivables();

        return $this->controller($receivables, $this->responseService($receivables))->payment(
            new Request('GET', '/news/scan/' . $formId . '/payment/' . $responseId, [], [], [], []),
            ['form_id' => (string) $formId, 'response_id' => (string) $responseId]
        );
    }

    /**
     * Whoever holds the door takes the payment, account visibility or not:
     * what is still due, the QR and the transfer details, in the dialog's
     * marked content — recalculated and never cached.
     */
    public function testThePaymentOfABookingShowsWhatIsStillDueInTheDialogsContent(): void
    {
        [$formId, $responseId] = $this->payingBooking();

        $response = $this->payment($formId, $responseId);
        $body = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertStringContainsString('data-document-reader-content', $body);
        $this->assertStringContainsString('data-document-reader-title="Paiement — Roskam"', $body);
        $this->assertStringContainsString('46,00', $body);
        $this->assertStringContainsString('4,00', $body, 'already received');
        $this->assertStringContainsString('data:image/png;base64,', $body);
        $this->assertStringContainsString('BE68539007547034', $body);
        $this->assertStringContainsString('Unité Test', $body);
        $this->assertStringContainsString('+++100/0000/00034+++', $body);
    }

    public function testABookingThatAsksForNothingMoreSaysSo(): void
    {
        [$formId, $responseId] = $this->payingBooking();

        $body = $this->payment($formId, $responseId, $this->receivables(0))->getBody();

        $this->assertStringContainsString('ne demande plus rien', $body);
        $this->assertStringNotContainsString('data:image/png', $body);
    }

    /**
     * PR #1637 review: a booking that still owes, on an account whose IBAN
     * is gone, is not « nothing owed ». The dialog says the QR could not
     * be produced and still gives the amount and the communication.
     */
    public function testABookingThatStillOwesWithoutAQrSaysSoRatherThanNothingIsOwed(): void
    {
        [$formId, $responseId] = $this->payingBooking();
        $this->ibanOfAccount7 = null;

        $body = $this->payment($formId, $responseId)->getBody();

        $this->assertStringNotContainsString('ne demande plus rien', $body);
        $this->assertStringContainsString('pas pu être produit', $body);
        $this->assertStringContainsString('46,00', $body);
        $this->assertStringContainsString('+++100/0000/00034+++', $body);
        $this->assertStringNotContainsString('data:image/png', $body);
        $this->assertStringNotContainsString('suffisent pour faire le virement', $body, 'no IBAN, no transfer');
        $this->assertStringContainsString('faites compléter le compte destinataire', $body);
    }

    /**
     * PR #1637 review: a receivable whose standing Finance cannot give is
     * not « nothing owed » either. The dialog says the amount could not be
     * read and that the booking must not be taken as paid, with the
     * transfer details it knows and no QR.
     */
    public function testABookingWhoseStandingCannotBeReadIsNeverShownAsPaid(): void
    {
        [$formId, $responseId] = $this->payingBooking();
        $receivables = $this->createStub(ExpectedReceivableInterface::class);
        $receivables->method('getReceivableStanding')->willReturn(null);

        $response = $this->payment($formId, $responseId, $receivables);
        $body = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('ne demande plus rien', $body);
        $this->assertStringContainsString("pas pu être lu", $body);
        $this->assertStringContainsString('comme payée', $body);
        $this->assertStringContainsString('BE68539007547034', $body);
        $this->assertStringContainsString('+++100/0000/00034+++', $body);
        $this->assertStringNotContainsString('data:image/png', $body);
    }

    /**
     * The door's payment is bounded by the door: a booking of another
     * evening, an evening this person may not scan, or an id that does not
     * exist answers 404, never a payment.
     */
    public function testOnlyABookingOfAnEveningThisPersonMayScanIsShown(): void
    {
        [$formId, $responseId] = $this->payingBooking();
        [, $otherForm] = $this->event('Marché de Noël');
        $other = $this->booking($otherForm, 'Delvaux', 'b@test.com');

        $this->assertSame(404, $this->payment($formId, $other)->getStatusCode(), 'another evening');
        $this->assertSame(404, $this->payment($formId, 999999)->getStatusCode(), 'unknown');

        [$staffForm, $staffResponse] = $this->payingBooking('admin');
        $this->assertSame(404, $this->payment($staffForm, $staffResponse)->getStatusCode(), 'not scannable');
        $this->assertSame(200, $this->payment($formId, $responseId)->getStatusCode());
    }

    /** « Qui a montré ce QR ? » — identifiers only. */
    public function testShowingThePaymentIsJournalledWithIdentifiersOnly(): void
    {
        [$formId, $responseId] = $this->payingBooking();

        $this->payment($formId, $responseId);

        $row = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'ticket_payment_shown'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('info', $row['level']);
        $this->assertSame(
            ['form_id' => $formId, 'response_id' => $responseId, 'receivable_id' => 55],
            json_decode((string) $row['context'], true)
        );
        $this->assertStringNotContainsString('Roskam', (string) $row['description'] . (string) $row['context']);
    }

    /**
     * Issue #1621: an intendant holds the door of an evening whose form is
     * set to « intendant », and sees no tab nor trail step leading to the
     * article's management pages, which are `chief`.
     */
    public function testAnIntendantHoldsTheDoorOfAnIntendantEveningWithoutManagementLinks(): void
    {
        [$articleId, $formId] = $this->event('Souper spaghetti', true, null, 'intendant');
        [, $chiefForm] = $this->event('Weekend de staff');
        $this->booking($formId, 'Roskam', 'a@test.com');
        $this->booking($chiefForm, 'Delvaux', 'b@test.com');
        AuthSession::login($this->accountId, 'chief@test.com', 'intendant');

        $door = $this->controller()->event(
            new Request('GET', '/news/scan/' . $formId, [], [], [], []),
            ['form_id' => (string) $formId]
        );
        $this->assertSame(200, $door->getStatusCode());
        $this->assertStringNotContainsString('/news/' . $articleId . '/gerer', $door->getBody());

        $this->assertSame(404, $this->controller()->event(
            new Request('GET', '/news/scan/' . $chiefForm, [], [], [], []),
            ['form_id' => (string) $chiefForm]
        )->getStatusCode(), 'an evening set to chief stays closed');

        // One evening this intendant may scan: the generic page goes straight there.
        $index = $this->controller()->index(new Request('GET', '/news/scan', [], [], [], []), []);
        $this->assertSame('/news/scan/' . $formId, $index->getHeaders()['Location'] ?? null);
    }

    public function testAChiefStillHasTheArticlesTabsOnTheDoor(): void
    {
        [$articleId, $formId] = $this->event('Souper spaghetti');

        $body = $this->controller()->event(
            new Request('GET', '/news/scan/' . $formId, [], [], [], []),
            ['form_id' => (string) $formId]
        )->getBody();

        $this->assertStringContainsString('/news/' . $articleId . '/gerer', $body);
    }
}
