<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\News\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Mail\MailService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\Finance\Api\SepaQrCodeInterface;
use Modules\Finance\Api\StructuredCommunicationInterface;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormField;
use Modules\News\Repository\FormResponse;
use Modules\News\Repository\FormFieldRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\NewsException;
use Modules\News\Service\ResponseService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\UsesProductionEngine;

/**
 * Issue #1507: two submissions of one form at the same instant — a double
 * click, two tabs. « Already answered » and « the same submission twice »
 * were checked before the transaction, so both requests passed them and a
 * paying form got two responses and two receivables. They are now checked
 * under a lock on the form's row, which only the production engine takes
 * (`FOR UPDATE`): the first request is replayed here on a second
 * connection, holding that lock with its response written and not yet
 * committed, while the second one arrives.
 */
#[Group('database')]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class ResponseSubmissionOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const CONTACT = 'parent@test.com';

    private \PDO $pdo;
    private \PDO $other;
    private EncryptionService $encryption;
    private Article $article;
    private int $formId;
    private FormField $field;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->other = self::productionEngineConnection(
            (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn()
        )->getPdo();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', str_repeat('a', 64)]);
        $this->accountId = (int) $this->pdo->lastInsertId();
        $articles = new ArticleRepository($this->pdo);
        $articleId = $articles->create('Camp', Article::VISIBILITY_PUBLIC, false, null, null, $this->accountId);
        $article = $articles->findById($articleId);
        $this->assertNotNull($article);
        $this->article = $article;
        $this->formId = (new FormRepository($this->pdo))->create(
            $articleId,
            NewsForm::ACCESS_PUBLIC,
            NewsForm::RESPONSE_LIMIT_UNLIMITED,
            null,
            null,
            false,
            'chief',
            null,
            null
        );
        $fields = new FormFieldRepository($this->pdo);
        $field = $fields->findById(
            $fields->create($this->formId, 0, FormField::TYPE_NUMBER, 'Repas', false, null, null, null, 5.0, null)
        );
        $this->assertNotNull($field);
        $this->field = $field;
    }

    private function form(string $limit, ?int $financeAccountId = null): NewsForm
    {
        $forms = new FormRepository($this->pdo);
        $forms->update(
            $this->formId,
            NewsForm::ACCESS_PUBLIC,
            $limit,
            null,
            null,
            false,
            'chief',
            null,
            $financeAccountId,
            financeCategoryId: $financeAccountId !== null ? 9 : null
        );
        $form = $forms->findById($this->formId);
        $this->assertNotNull($form);

        return $form;
    }

    /**
     * The responses as the service reads them, noting whether the two
     * checks were asked: before the form's lock, they read nothing the
     * first request has not committed, which is how both requests passed.
     */
    private function checkingResponses(): FormResponseRepository
    {
        return new class ($this->pdo, $this->encryption) extends FormResponseRepository {
            public bool $checked = false;

            public function findRecentByContact(int $formId, string $contactEmail, string $sinceDatetime): array
            {
                $this->checked = true;

                return parent::findRecentByContact($formId, $contactEmail, $sinceDatetime);
            }

            public function findByAccountAndForm(int $formId, int $userAccountId): ?FormResponse
            {
                $this->checked = true;

                return parent::findByAccountAndForm($formId, $userAccountId);
            }
        };
    }

    private function service(
        FormResponseRepository $responses,
        ?ExpectedReceivableInterface $receivables = null
    ): ResponseService {
        $connection = Connection::withPdo($this->pdo);
        $twig = \Core\View\TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['news' => dirname(__DIR__, 4) . '/modules/news/views']
        );
        $twig->addGlobal('site_name', 'Test Unit');
        $structured = $this->createStub(StructuredCommunicationInterface::class);
        $structured->method('issue')->willReturnCallback(
            static fn (callable $create): array => ['+++100/0000/00034+++', $create('+++100/0000/00034+++')]
        );
        $account = $this->createStub(FinanceAccountInterface::class);
        $account->method('getConfiguredAccounts')->willReturn([
            [
                'id' => 7,
                'name' => 'Compte',
                'iban' => 'BE68539007547034',
                'holder_name' => 'Unité',
                'section_id' => null,
            ],
        ]);
        $qr = $this->createStub(SepaQrCodeInterface::class);
        $qr->method('generatePng')->willReturn('png');

        return new ResponseService(
            $responses,
            new RoleResolver(new MemberYearRepository($this->pdo), $this->encryption, $this->pdo),
            new SectionService(
                new SectionRepository($connection),
                new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
            ),
            $this->createStub(MailService::class),
            EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'news'),
            new ShortUrlService(new ShortUrlRepository($this->pdo, $this->encryption)),
            'https://example.com',
            'Test Unit',
            $structured,
            $receivables,
            $qr,
            $account,
            null,
            new \Modules\News\Service\TicketService($responses),
            null,
            new FormFieldRepository($this->pdo)
        );
    }

    /**
     * The first request, in flight on the other connection: the form's
     * row locked, its response written, nothing committed yet.
     */
    private function firstRequestInFlight(?int $accountId, string $answer): FormResponseRepository
    {
        $responses = new FormResponseRepository($this->other, $this->encryption);
        $this->other->beginTransaction();
        $responses->lockForm($this->formId);
        $responses->create($this->formId, $accountId, null, self::CONTACT, [$this->field->id => $answer], null, null);

        return $responses;
    }

    /**
     * The second request, sent while the first holds the form; the first is
     * committed afterwards whatever happened, so a request that did not
     * wait — the regression this class exists for — fails its own
     * assertions instead of leaving the form locked for every test after it.
     *
     * @param callable(): mixed $second
     * @return string why the second request stopped, empty when it did not
     */
    private function secondRequestWhileTheFirstHoldsTheForm(callable $second): string
    {
        try {
            $second();

            return '';
        } catch (\PDOException $e) {
            return $e->getMessage();
        } finally {
            $this->other->commit();
        }
    }

    private function responseCount(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM news_form_responses WHERE form_id = ?');
        $stmt->execute([$this->formId]);

        return (int) $stmt->fetchColumn();
    }

    /** @param array<int, string> $answers */
    private function submit(ResponseService $service, NewsForm $form, ?int $accountId, array $answers): mixed
    {
        return $service->submit(
            $this->article,
            $form,
            [$this->field],
            $accountId,
            null,
            1,
            self::CONTACT,
            $answers,
            null
        );
    }

    /**
     * A paying form, a double click: the second request waits for the
     * first, then gets its response back — one response, one receivable.
     */
    public function testADoubleClickOnAPayingFormMakesOneResponseAndOneReceivable(): void
    {
        $form = $this->form(NewsForm::RESPONSE_LIMIT_UNLIMITED, 7);
        $receivables = $this->createMock(ExpectedReceivableInterface::class);
        $receivables->expects($this->never())->method('createReceivable');
        $responses = $this->checkingResponses();
        $service = $this->service($responses, $receivables);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->firstRequestInFlight(null, '2');
        $waited = $this->secondRequestWhileTheFirstHoldsTheForm(
            fn() => $this->submit($service, $form, null, [$this->field->id => '2'])
        );

        $this->assertStringContainsString('Lock wait timeout', $waited);
        $this->assertFalse($responses->checked, 'the duplicate was looked for before the form was locked');
        $this->assertFalse($this->pdo->inTransaction(), 'the waiting request rolled back');

        $response = $this->submit($service, $form, null, [$this->field->id => '2']);

        $this->assertSame(1, $this->responseCount());
        $this->assertNull($response->receivableId, 'the first response, not a new one with its own receivable');
    }

    /** « One response per account »: the second request, once the first is committed, is refused. */
    public function testTwoTabsOfAOneResponseFormMakeOneResponse(): void
    {
        $form = $this->form(NewsForm::RESPONSE_LIMIT_ONE_PER_ACCOUNT);
        $responses = $this->checkingResponses();
        $service = $this->service($responses);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->firstRequestInFlight($this->accountId, '1');
        $waited = $this->secondRequestWhileTheFirstHoldsTheForm(
            fn() => $this->submit($service, $form, $this->accountId, [$this->field->id => '3'])
        );

        $this->assertStringContainsString('Lock wait timeout', $waited);
        $this->assertFalse($responses->checked, '« already answered » was asked before the form was locked');

        try {
            $this->submit($service, $form, $this->accountId, [$this->field->id => '3']);
            $this->fail('A second response was accepted on a one-response form.');
        } catch (NewsException $e) {
            $this->assertSame('Vous avez déjà répondu à ce formulaire.', $e->getMessage());
        }
        $this->assertSame(1, $this->responseCount());
    }
}
