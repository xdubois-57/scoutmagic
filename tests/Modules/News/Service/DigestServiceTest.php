<?php

declare(strict_types=1);

namespace Tests\Modules\News\Service;

use Tests\Core\Mail\Template\EmailTemplateRendererFactory;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Security\EncryptionService;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\DigestService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\News\NewsTestHelper;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
// This class builds its doubles once (in setUp() or a shared helper) and
// hands the same ones to every test: some tests set expectations on
// them, the others only need their answers, and PHPUnit would report
// each of those as a mock with no expectation (issue #665).
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class DigestServiceTest extends TestCase
{
    private \PDO $pdo;
    private FormRepository $formRepository;
    private FormResponseRepository $responseRepository;
    private ArticleRepository $articleRepository;
    private MailService $mailService;
    private int $articleId;
    private int $authorId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        NewsTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->formRepository = new FormRepository($this->pdo);
        $this->responseRepository = new FormResponseRepository($this->pdo, $encryption);
        $this->articleRepository = new ArticleRepository($this->pdo);
        $this->mailService = $this->createMock(MailService::class);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([$encryption->encrypt('author@test.com', 'user_accounts.email'), $encryption->blindIndex('author@test.com', 'email')]);
        $this->authorId = (int) $this->pdo->lastInsertId();
        $this->articleId = $this->articleRepository->create('Camp', Article::VISIBILITY_PUBLIC, false, null, null, $this->authorId);
    }

    private function service(?MailService $mailService = null, bool $journal = false): DigestService
    {
        $twig = new Environment(new ArrayLoader([
            '@news/email/digest.html.twig' => 'html',
            '@news/email/digest.text.twig' => 'text',
        ]));

        return new DigestService(
            $this->formRepository, $this->responseRepository, $this->articleRepository,
            $mailService ?? $this->mailService, EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'news'), 'Test Unit', 'https://example.com',
            $journal ? new JournalService(new JournalRepository($this->pdo)) : null
        );
    }

    /** A form with its article and one new response, mailing $address. */
    private function formWithAResponse(string $title, string $address): int
    {
        $articleId = $this->articleRepository->create($title, Article::VISIBILITY_PUBLIC, false, null, null, $this->authorId);
        $formId = $this->formRepository->create($articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED, null, null, false, 'chief', $address, null);
        $this->responseRepository->create($formId, null, null, 'parent@test.com', [], null, null);

        return $formId;
    }

    /** @return list<array<string, mixed>> the context of each journal line of one type */
    private function journalContexts(string $type): array
    {
        $stmt = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ? ORDER BY id');
        $stmt->execute([$type]);

        return array_map(static fn (string $json): array => (array) json_decode($json, true), $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * **One refused address no longer costs the others their digest**
     * (issue #1446). The relay refuses the first form's address: the
     * other two still go out, the first is NOT marked as sent, and the line
     * in the journal carries its identifier and the class of the error —
     * no address, no article title.
     */
    public function testARefusedSendDoesNotStopTheFormsAfterIt(): void
    {
        $first = $this->formWithAResponse('Camp des loups', 'refusee@unite.test');
        $second = $this->formWithAResponse('Weekend', 'deux@unite.test');
        $third = $this->formWithAResponse('Fête', 'trois@unite.test');
        $sentTo = [];
        $this->mailService->method('send')->willReturnCallback(function (string $to) use (&$sentTo): void {
            if ($to === 'refusee@unite.test') {
                throw new MailException('recipient refused');
            }
            $sentTo[] = $to;
        });

        $this->service(null, true)->sendPendingDigests();

        $this->assertSame(['deux@unite.test', 'trois@unite.test'], $sentTo);
        $this->assertNull($this->formRepository->findById($first)->lastDigestSentAt, 'Still to be sent.');
        $this->assertNotNull($this->formRepository->findById($second)->lastDigestSentAt);
        $this->assertNotNull($this->formRepository->findById($third)->lastDigestSentAt);
        $this->assertSame(
            [['form_id' => $first, 'error_class' => MailException::class]],
            $this->journalContexts('digest_email_failed')
        );
        $this->assertSame(
            [['forms' => 3, 'sent' => 2, 'failed' => 1]],
            $this->journalContexts('digest_pass_summary')
        );
        $log = (string) $this->pdo->query('SELECT GROUP_CONCAT(context) FROM event_log')->fetchColumn();
        foreach (['refusee@unite.test', 'Camp des loups', 'unite.test'] as $private) {
            $this->assertStringNotContainsString($private, $log, 'Neither an address nor a title in the journal.');
        }
    }

    /**
     * A journal that cannot be written is not a reason to leave the loop: the
     * failure of the first form is logged to the PHP error log instead, and
     * the next forms are still sent (the very abort issue #1446 removes,
     * which a bare `log()` in the `catch` would bring back).
     */
    public function testAJournalThatCannotBeWrittenDoesNotEndThePass(): void
    {
        $first = $this->formWithAResponse('Camp', 'refusee@unite.test');
        $second = $this->formWithAResponse('Weekend', 'deux@unite.test');
        $this->mailService->method('send')->willReturnCallback(function (string $to): void {
            if ($to === 'refusee@unite.test') {
                throw new MailException('recipient refused');
            }
        });
        $this->pdo->exec('DROP TABLE event_log');
        $previous = ini_set('error_log', sys_get_temp_dir() . '/digest-journal-' . uniqid() . '.log');

        try {
            $this->service(null, true)->sendPendingDigests();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $this->assertNull($this->formRepository->findById($first)->lastDigestSentAt);
        $this->assertNotNull($this->formRepository->findById($second)->lastDigestSentAt, 'The pass went on.');
    }

    /** What failed is sent by the next pass, once the address works, together with what came after. */
    public function testAFormWhoseDigestFailedIsSentByTheNextPass(): void
    {
        $formId = $this->formWithAResponse('Camp', 'resume@unite.test');
        $failing = $this->createMock(MailService::class);
        $failing->method('send')->willThrowException(new MailException('refused'));
        $this->service($failing, true)->sendPendingDigests();
        $this->responseRepository->create($formId, null, null, 'autre@test.com', [], null, null);

        $this->mailService->expects($this->once())->method('send')->with('resume@unite.test');
        $this->service()->sendPendingDigests();

        $this->assertNotNull($this->formRepository->findById($formId)->lastDigestSentAt);
    }

    /** The summary line says what a pass did, and only when it had something to send. */
    public function testThePassSummaryIsWrittenOnlyWhenADigestWasDue(): void
    {
        $this->formRepository->create($this->articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED, null, null, false, 'chief', 'resume@unite.test', null);
        $this->service(null, true)->sendPendingDigests();
        $this->assertSame([], $this->journalContexts('digest_pass_summary'), 'No response, nothing due.');

        $this->formWithAResponse('Camp', 'deux@unite.test');
        $this->service(null, true)->sendPendingDigests();
        $this->assertSame([['forms' => 2, 'sent' => 1, 'failed' => 0]], $this->journalContexts('digest_pass_summary'));
        $this->assertSame([], $this->journalContexts('digest_email_failed'));
    }

    public function testSendsNoEmailWhenNoNewResponses(): void
    {
        $this->formRepository->create($this->articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED, null, null, false, 'chief', 'resume@unite.test', null);

        $this->mailService->expects($this->never())->method('send');

        $this->service()->sendPendingDigests();
    }

    public function testSendsEmailWhenThereAreNewResponses(): void
    {
        $formId = $this->formRepository->create($this->articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED, null, null, false, 'chief', 'resume@unite.test', null);
        $this->responseRepository->create($formId, null, null, 'parent@test.com', [], null, null);

        // The form's own address, never the article author's. That is the
        // whole of issue #738: the author here is author@test.com, and a
        // digest arriving there would mean the address is still being
        // derived from `created_by`.
        $this->mailService->expects($this->once())->method('send')->with('resume@unite.test');

        $this->service()->sendPendingDigests();
    }

    public function testMarksDigestSentEvenWhenNoResponses(): void
    {
        $formId = $this->formRepository->create($this->articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED, null, null, false, 'chief', 'resume@unite.test', null);

        $this->service()->sendPendingDigests();

        $this->assertNotNull($this->formRepository->findById($formId)->lastDigestSentAt);
    }

    /**
     * No address is the off switch, and the only one there is now.
     */
    public function testIgnoresFormsWithNoDigestAddress(): void
    {
        $this->formRepository->create($this->articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED, null, null, false, 'chief', null, null);

        $this->mailService->expects($this->never())->method('send');

        $this->service()->sendPendingDigests();
    }

    public function testSecondRunOnlyCountsResponsesSinceLastDigest(): void
    {
        $formId = $this->formRepository->create($this->articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED, null, null, false, 'chief', 'resume@unite.test', null);
        $this->responseRepository->create($formId, null, null, 'first@test.com', [], null, null);

        // To the form's address, as the test above already says of the
        // first run (issues #439 and #738): a second run that mailed the
        // digest to somebody else would satisfy a bare count.
        $this->mailService->expects($this->once())->method('send')
            ->with($this->identicalTo('resume@unite.test'));
        $this->service()->sendPendingDigests();

        // Second run, no new responses since — no further email.
        $mailService2 = $this->createMock(MailService::class);
        $mailService2->expects($this->never())->method('send');

        $this->service($mailService2)->sendPendingDigests();
    }
}
