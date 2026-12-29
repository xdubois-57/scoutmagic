<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\News\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use Core\View\TwigFactory;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\ImposedCommunicationService;
use Modules\Finance\Service\SepaQrCodeService;
use Modules\Finance\Service\StructuredCommunicationService;
use Modules\News\Controller\ManualResponseController;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormField;
use Modules\News\Repository\FormFieldRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponse;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\ArticleService;
use Modules\News\Service\FormService;
use Modules\News\Service\ResponseService;
use Modules\News\Service\TicketService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\News\NewsTestHelper;
use Tests\UsesProductionEngine;

/**
 * « Ajouter une réponse » (issue #2201), from the request to the rows: the
 * news module and the finance one together, on the production engine, since
 * what matters most here is that the response, its receivable and its
 * attachments are written together or not at all.
 */
#[Group('database')]
#[AllowMockObjectsWithoutExpectations]
final class ManualResponseOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const COMMUNICATION = '+++123/4567/89002+++';
    private const CONTACT = 'famille@example.test';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $accounts;
    private FormResponseRepository $responses;
    private int $superadminId;
    private int $articleId;
    private int $formId;
    private int $meals;
    private int $financeAccountId;
    private int $categoryId;
    private int $yearId;
    /** @var list<string> the addresses a message left for */
    private array $sent = [];
    private bool $mailWorks = true;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $this->responses = new FormResponseRepository($this->pdo, $this->encryption);
        $this->superadminId = $this->account('chef@example.test');
        $this->yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31', true);

        $bank = new AccountRepository($this->pdo, $this->encryption);
        $this->financeAccountId = $bank->create('Unité', Account::TYPE_BANK, null, 'BE68539007547034', 'Unité', 'intendant');
        $bank->updateStatus($this->financeAccountId, Account::STATUS_ACTIVE);
        $this->categoryId = FinanceTestHelper::createCategory($this->pdo);

        $articles = new ArticleRepository($this->pdo);
        $this->articleId = NewsTestHelper::publish(
            $this->pdo,
            $articles->create('Souper', Article::VISIBILITY_PUBLIC, false, null, null, $this->superadminId)
        );
        $this->formId = (new FormRepository($this->pdo))->create(
            $this->articleId,
            NewsForm::ACCESS_PUBLIC,
            NewsForm::RESPONSE_LIMIT_UNLIMITED,
            null,
            null,
            false,
            'chief',
            null,
            null
        );
        $this->meals = (new FormFieldRepository($this->pdo))
            ->create($this->formId, 0, FormField::TYPE_NUMBER, 'Repas', true, null, null, 10, 12.5, null);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login($this->superadminId, 'chef@example.test', 'superadmin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    // --- who ---

    /** @return array<string, array{string, string}> */
    public static function deniedProvider(): array
    {
        $cases = [];
        foreach (['fields', 'searchAccounts', 'checkCommunication', 'create'] as $action) {
            foreach (['admin', 'chief', 'intendant'] as $role) {
                $cases["{$action} ({$role})"] = [$action, $role];
            }
        }

        return $cases;
    }

    /** The manifest says superadmin; the controller does not rely on it. */
    #[DataProvider('deniedProvider')]
    public function testAnyOtherRoleIsRefused(string $action, string $role): void
    {
        AuthSession::login($this->superadminId, 'chef@example.test', $role);

        $this->assertSame(403, $this->call($action, $this->answers())->getStatusCode());
        $this->assertSame([], $this->all());
    }

    public function testEveryRouteIsDeclaredForTheSuperadminAlone(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/news/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $floors = [];
        foreach ($manifest['routes'] as $route) {
            if (str_ends_with($route['controller'], 'ManualResponseController')) {
                $floors[$route['action']] = $route['role_min'];
            }
        }
        ksort($floors);

        $this->assertSame([
            'checkCommunication' => 'superadmin',
            'create' => 'superadmin',
            'fields' => 'superadmin',
            'searchAccounts' => 'superadmin',
        ], $floors);
    }

    public function testARequestWithoutItsTokenIsRefused(): void
    {
        $response = $this->call('create', ['_csrf_token' => 'wrong'] + $this->answers());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->all());
    }

    // --- the form's own state ---

    public function testAClosedFormAcceptsOne(): void
    {
        $this->form(['closed' => true]);

        $this->assertAdded($this->call('create', $this->answers()));

        $response = $this->only();
        $this->assertTrue($response->addedManually);
        $this->assertSame(self::CONTACT, $response->contactEmail);
        $this->assertNull($response->userAccountId);
        $this->assertSame([$this->meals => '2'], $this->responses->getValues($response->id));
    }

    public function testAnImportedFormRefuses(): void
    {
        $this->pdo->prepare("UPDATE news_articles SET imported_at = '2026-11-01 10:00:00' WHERE id = ?")
            ->execute([$this->articleId]);
        $article = (new ArticleRepository($this->pdo))->findById($this->articleId);
        $this->assertTrue($article?->isImported());

        $response = $this->call('create', $this->answers());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(ArticleService::IMPORTED_FORM_MESSAGE, $this->data($response)['error']);
        $this->assertSame([], $this->all());
    }

    public function testAnArticleThatIsNotOnlineRefuses(): void
    {
        $this->pdo->prepare('UPDATE news_articles SET published_at = NULL WHERE id = ?')->execute([$this->articleId]);

        $this->assertSame(409, $this->call('create', $this->answers())->getStatusCode());
        $this->assertSame([], $this->all());
    }

    public function testThePlacesLeftAreStillCounted(): void
    {
        $refused = $this->call('create', $this->answers(11));

        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame([], $this->all());
        $this->assertAdded($this->call('create', $this->answers(10)));
        $this->assertSame(422, $this->call('create', $this->answers(1))->getStatusCode());
        $this->assertCount(1, $this->all());
    }

    public function testAnAddressIsRequired(): void
    {
        $refused = $this->call('create', ['contact_email' => 'pas une adresse'] + $this->answers());

        $this->assertSame(422, $refused->getStatusCode());
        $this->assertStringContainsString('adresse e-mail valide', $this->data($refused)['error']);
    }

    public function testAnIdentifiedFormTakesTheAccountChosenAndItsLimitAppliesToIt(): void
    {
        $this->form(['access' => NewsForm::ACCESS_IDENTIFIED, 'limit' => NewsForm::RESPONSE_LIMIT_ONE_PER_ACCOUNT]);
        $parent = $this->account('parent@example.test', 'Camille', 'Dupont');

        $without = $this->call('create', $this->answers());
        $this->assertSame('Choisissez le compte du répondant.', $this->data($without)['error']);

        // The address is the account's, whatever else was posted.
        $this->assertAdded($this->call('create', ['account_id' => (string) $parent] + $this->answers()));
        $this->assertSame($parent, $this->only()->userAccountId);
        $this->assertSame('parent@example.test', $this->only()->contactEmail);

        $again = $this->call('create', ['account_id' => (string) $parent] + $this->answers());
        $this->assertSame('Ce compte a déjà répondu à ce formulaire.', $this->data($again)['error']);
        $this->assertCount(1, $this->all());
    }

    public function testAnAccountIsFoundByNameOrAddressOnAnIdentifiedFormOnly(): void
    {
        $parent = $this->account('parent@example.test', 'Zoé', 'Dupont');
        $inactive = $this->account('ancien@example.test', 'Zoé', 'Martin');
        $this->pdo->prepare('UPDATE user_accounts SET is_active = 0 WHERE id = ?')->execute([$inactive]);

        $this->assertSame([], $this->search('zoe'));
        $this->form(['access' => NewsForm::ACCESS_IDENTIFIED]);

        $this->assertSame([$parent], array_column($this->search('zoe'), 'id'));
        $other = $this->account('irina@example.test', 'Ирина', 'Иванова');
        $this->assertSame([$other], array_column($this->search('ирина'), 'id'));
        $this->assertSame([$parent], array_column($this->search('dupont zoé'), 'id'));
        $this->assertSame([$parent], array_column($this->search('PARENT@'), 'id'));
        $this->assertSame([], $this->search('z'));
    }

    // --- once, whatever is clicked ---

    public function testTheSameDialogSentTwiceMakesOneResponseAndOneEmail(): void
    {
        $answers = ['send_confirmation' => '1'] + $this->answers();

        $this->assertAdded($this->call('create', $answers));
        $this->assertAdded($this->call('create', $answers));

        $this->assertCount(1, $this->all());
        $this->assertSame([self::CONTACT], $this->sent);
        $this->assertSame(1, $this->journaled());
    }

    /** Two families entered one after the other may well answer alike. */
    public function testTwoDialogsWithTheSameAnswersMakeTwoResponses(): void
    {
        $this->assertAdded($this->call('create', $this->answers()));
        $this->assertAdded($this->call('create', $this->answers()));

        $this->assertCount(2, $this->all());
    }

    public function testARetryAfterARefusalMakesOneResponse(): void
    {
        $answers = $this->answers(11);
        $this->assertSame(422, $this->call('create', $answers)->getStatusCode());

        $answers['field_' . $this->meals] = '2';
        $this->assertAdded($this->call('create', $answers));

        $this->assertCount(1, $this->all());
    }

    /** The place the lost response took is not held against its own retry. */
    public function testARetryFindsItsResponseEvenWhenTheFormWouldNowRefuseTheAnswer(): void
    {
        $answers = $this->answers();
        $this->assertAdded($this->call('create', $answers));
        $answers['field_' . $this->meals] = '-1';

        $this->assertAdded($this->call('create', $answers));

        $this->assertCount(1, $this->all());
        $this->assertSame(1, $this->journaled());
    }

    public function testAResponseIsNotKeptWithoutTheLineThatSaysWhoAddedIt(): void
    {
        $this->pdo->exec('CREATE TRIGGER manual_response_refused BEFORE INSERT ON event_log
            FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'refused by the test\'');
        try {
            $this->call('create', $this->answers());
            $this->fail('The response was written.');
        } catch (\PDOException) {
            $this->assertSame([], $this->all());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS manual_response_refused');
        }
    }

    // --- the e-mail and the ticket ---

    public function testNothingLeavesUnlessAskedAndTheTicketIsIssuedAllTheSame(): void
    {
        $this->form(['ticket' => true]);

        $this->assertAdded($this->call('create', $this->answers()));

        $this->assertSame([], $this->sent);
        $this->assertNotNull($this->only()->ticketReference);
    }

    public function testAnEmailThatFailsIsSaidAndTheResponseStays(): void
    {
        $this->mailWorks = false;

        $this->assertAdded($this->call('create', ['send_confirmation' => '1'] + $this->answers()));

        $flash = FlashMessage::get();
        $this->assertSame('warning', $flash['type'] ?? null);
        $this->assertStringContainsString('n\'a pas pu être envoyé', $flash['message'] ?? '');
        $this->assertCount(1, $this->all());
    }

    // --- the payment ---

    public function testAGeneratedCommunicationOpensTheUsualReceivable(): void
    {
        $this->form(['paying' => true]);

        $this->assertAdded($this->call('create', $this->answers()));

        $response = $this->only();
        $this->assertNotNull($response->structuredCommunication);
        $this->assertSame(2500, $this->receivable($response)['amount_due_cents']);
        $this->assertSame('Réponse ajoutée. Elle attend son paiement.', FlashMessage::get()['message'] ?? null);
    }

    public function testTheCommunicationTheFamilyHasIsKeptAndTheOldTransferPaysForIt(): void
    {
        $this->form(['paying' => true]);
        $old = $this->movement(25.0, '2024-05-02');
        $check = $this->check('123 4567 89002');
        $this->assertSame('free', $check['status']);
        $this->assertSame([[$old, true, 'Non imputé']], array_map(
            static fn (array $m): array => [$m['id'], $m['attachable'], $m['state']],
            $check['movements']
        ));

        $this->assertAdded($this->call('create', $this->own([$old], $check) + $this->answers()));

        $response = $this->only();
        $this->assertSame(self::COMMUNICATION, $response->structuredCommunication);
        $this->assertSame(self::COMMUNICATION, $this->receivable($response)['communication']);
        $this->assertSame(
            'Réponse ajoutée. 25,00 € rattachés : elle est payée.',
            FlashMessage::get()['message'] ?? null
        );
    }

    public function testAnInvalidOrTakenCommunicationIsRefusedAndTheDialogToldToCheckAgain(): void
    {
        $this->form(['paying' => true]);
        $this->assertSame('invalid', $this->check('123')['status']);
        FinanceTestHelper::receivableService($this->pdo, $this->encryption)->createReceivable(
            'rental',
            1,
            $this->financeAccountId,
            100,
            self::COMMUNICATION,
            null,
            $this->categoryId
        );
        $taken = $this->check(self::COMMUNICATION);
        $this->assertSame('taken', $taken['status']);

        foreach (['123', self::COMMUNICATION] as $typed) {
            $refused = $this->call('create', ['communication' => $typed] + $this->own([], $taken) + $this->answers());
            $this->assertSame(422, $refused->getStatusCode());
            $this->assertTrue($this->data($refused)['recheck']);
        }
        $this->assertSame([], $this->all());
    }

    public function testATransferImportedSinceTheCheckStopsEverything(): void
    {
        $this->form(['paying' => true]);
        $check = $this->check(self::COMMUNICATION);
        $this->movement(25.0, '2024-05-02');

        $refused = $this->call('create', $this->own([], $check) + $this->answers());

        $this->assertStringContainsString('ont changé depuis la vérification', $this->data($refused)['error']);
        $this->assertSame([], $this->all());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_expected_receivables')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_issued_communications')->fetchColumn());
    }

    /** The response fails after the receivable was raised: neither is left. */
    public function testAResponseThatCannotBeWrittenLeavesNoReceivable(): void
    {
        $this->form(['paying' => true]);
        $old = $this->movement(25.0, '2024-05-02');
        $check = $this->check(self::COMMUNICATION);
        $this->pdo->exec('CREATE TRIGGER manual_response_refused BEFORE INSERT ON news_form_response_values
            FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'refused by the test\'');
        try {
            $this->call('create', $this->own([$old], $check) + $this->answers());
            $this->fail('The response was written.');
        } catch (\PDOException) {
            foreach (['finance_expected_receivables', 'finance_receivable_allocations', 'finance_issued_communications'] as $table) {
                $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), $table);
            }
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS manual_response_refused');
        }
    }

    // --- the dialog ---

    public function testTheDialogCarriesTheFormsFieldsAndANewTokenEachTime(): void
    {
        $this->form(['paying' => true, 'ticket' => true]);

        $first = $this->call('fields', [])->getBody();
        $second = $this->call('fields', [])->getBody();

        $this->assertStringContainsString('name="field_' . $this->meals . '"', $first);
        $this->assertStringContainsString('name="contact_email"', $first);
        $this->assertStringContainsString('Utiliser une communication déjà donnée à la famille', $first);
        $this->assertStringContainsString('Le billet est tout de même créé', $first);
        $this->assertStringNotContainsString('name="send_confirmation" value="1" checked', $first);
        $this->assertSame(1, preg_match('/name="token" value="([0-9a-f]{32})"/', $first, $one));
        $this->assertSame(1, preg_match('/name="token" value="([0-9a-f]{32})"/', $second, $two));
        $this->assertNotSame($one[1], $two[1]);
    }

    public function testAFreeFormShowsNoPaymentBlockAndAnIdentifiedOneAsksForTheAccountFirst(): void
    {
        $this->assertStringNotContainsString('communication_mode', $this->call('fields', [])->getBody());

        $this->form(['access' => NewsForm::ACCESS_IDENTIFIED]);
        $before = $this->call('fields', [])->getBody();
        $this->assertStringContainsString('Compte du répondant', $before);
        $this->assertStringNotContainsString('name="field_', $before);
    }

    // --- helpers ---

    /** @param array{closed?: bool, access?: string, limit?: string, paying?: bool, ticket?: bool} $options */
    private function form(array $options): void
    {
        $paying = $options['paying'] ?? false;
        (new FormRepository($this->pdo))->update(
            $this->formId,
            $options['access'] ?? NewsForm::ACCESS_PUBLIC,
            $options['limit'] ?? NewsForm::RESPONSE_LIMIT_UNLIMITED,
            null,
            null,
            $options['closed'] ?? false,
            'chief',
            null,
            $paying ? $this->financeAccountId : null,
            $options['ticket'] ?? false,
            financeCategoryId: $paying ? $this->categoryId : null
        );
    }

    /** @return array<string, mixed> a dialog freshly opened and filled in */
    private function answers(int $meals = 2): array
    {
        return [
            '_csrf_token' => CsrfGuard::generateToken(),
            'token' => bin2hex(random_bytes(16)),
            'contact_email' => self::CONTACT,
            'field_' . $this->meals => (string) $meals,
        ];
    }

    /**
     * @param list<int> $attach
     * @param array<string, mixed> $check
     * @return array<string, mixed>
     */
    private function own(array $attach, array $check): array
    {
        return [
            'communication_mode' => 'own',
            'communication' => self::COMMUNICATION,
            'attach' => $attach,
            'fingerprint' => $check['fingerprint'],
        ];
    }

    /** @return array<string, mixed> */
    private function check(string $typed): array
    {
        return $this->data($this->call('checkCommunication', [
            '_csrf_token' => CsrfGuard::generateToken(),
            'communication' => $typed,
        ]));
    }

    /** @return list<array<string, mixed>> */
    private function search(string $query): array
    {
        return $this->data($this->controller()->searchAccounts(
            new Request('GET', '/', ['q' => $query], [], [], []),
            ['id' => (string) $this->articleId]
        ))['results'];
    }

    /** @param array<string, mixed> $data */
    private function call(string $action, array $data): Response
    {
        $request = new class ((string) json_encode($data)) extends Request {
            public function __construct(private string $raw)
            {
                parent::__construct('POST', '/', [], [], [], []);
            }

            public function getRawBody(): string
            {
                return $this->raw;
            }
        };

        return $this->controller()->{$action}($request, ['id' => (string) $this->articleId]);
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertAdded(Response $response): void
    {
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $this->assertTrue($this->data($response)['success']);
    }

    /** @return list<FormResponse> */
    private function all(): array
    {
        return array_values($this->responses->findByFormId($this->formId));
    }

    private function only(): FormResponse
    {
        $all = $this->all();
        $this->assertCount(1, $all);

        return $all[0];
    }

    /** @return array<string, mixed> */
    private function receivable(FormResponse $response): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_expected_receivables WHERE id = ?');
        $stmt->execute([$response->receivableId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return $row;
    }

    private function journaled(): int
    {
        return (int) $this->pdo
            ->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'form_response_added_manually'")
            ->fetchColumn();
    }

    private function account(string $email, ?string $firstName = null, ?string $lastName = null): int
    {
        $this->pdo->prepare('INSERT INTO user_accounts
            (email_encrypted, email_blind_index, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)')
            ->execute([
                $this->encryption->encrypt($email, 'user_accounts.email'),
                $this->encryption->blindIndex(EncryptionService::normalizeEmailForIndex($email), 'email'),
                $firstName !== null ? $this->encryption->encrypt($firstName, 'user_accounts.first_name') : null,
                $lastName !== null ? $this->encryption->encrypt($lastName, 'user_accounts.last_name') : null,
            ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function movement(float $amount, string $date): int
    {
        return (new TransactionRepository($this->pdo, $this->encryption))->create(
            $this->financeAccountId,
            $this->yearId,
            uniqid('ref-', true),
            $date,
            'Virement',
            $amount,
            null,
            null,
            Transaction::SOURCE_IMPORT,
            $date . ' 10:00:00',
            structuredCommunication: self::COMMUNICATION
        );
    }

    private function controller(): ManualResponseController
    {
        $connection = Connection::withPdo($this->pdo);
        $twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['news' => dirname(__DIR__, 4) . '/modules/news/views']
        );
        $twig->addGlobal('site_name', 'Test Unit');
        $shortUrls = new ShortUrlService(new ShortUrlRepository($this->pdo, $this->encryption));
        $forms = new FormRepository($this->pdo);
        $fields = new FormFieldRepository($this->pdo);
        $articles = new ArticleService(
            new ArticleRepository($this->pdo),
            $forms,
            new EditableContentService(new EditableContentRepository($this->pdo)),
            $shortUrls,
            new FileRepository($this->pdo)
        );
        $receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $receivableService = FinanceTestHelper::receivableService($this->pdo, $this->encryption, $receivables);
        $movements = new TransactionRepository($this->pdo, $this->encryption);
        $bank = new AccountRepository($this->pdo, $this->encryption);
        $imposed = new ImposedCommunicationService(
            $receivables,
            $movements,
            $bank,
            FinanceTestHelper::allocationService($this->pdo, $this->encryption, $receivables),
            $receivableService
        );
        $finance = $this->createStub(FinanceAccountInterface::class);
        $finance->method('getConfiguredAccounts')->willReturn([[
            'id' => $this->financeAccountId,
            'name' => 'Unité',
            'iban' => 'BE68539007547034',
            'holder_name' => 'Unité',
            'section_id' => null,
        ]]);
        $mail = $this->createStub(MailService::class);
        $mail->method('send')->willReturnCallback(function (string $to): bool {
            if (!$this->mailWorks) {
                throw new MailException('refused by the test');
            }
            $this->sent[] = $to;

            return true;
        });
        $journal = new JournalService(new JournalRepository($this->pdo));

        return new ManualResponseController(
            $twig,
            $articles,
            new FormService($forms, $fields, $articles, $this->responses),
            new ResponseService(
                $this->responses,
                new RoleResolver(new MemberYearRepository($this->pdo), $this->encryption, $this->pdo),
                new SectionService(
                    new SectionRepository($connection),
                    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
                ),
                $mail,
                EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'news'),
                $shortUrls,
                'https://example.com',
                'Test Unit',
                new StructuredCommunicationService($receivables),
                $receivableService,
                new SepaQrCodeService(),
                $finance,
                $journal,
                new TicketService($this->responses),
                null,
                $fields,
                imposedCommunication: $imposed
            ),
            new ScoutYearService($this->pdo),
            $this->accounts,
            $imposed,
            $receivableService
        );
    }
}
