<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\Finance\Controller\ReceiptController;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\Attachment;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\ReceiptMailSourceRepository;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\ReceiptExtractionService;
use Modules\Finance\Service\ReceiptService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Tests\TestTwig;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ReceiptControllerTest extends TestCase
{
    private \PDO $pdo;
    private ReceiptController $controller;
    private AccountRepository $accountRepository;
    private AttachmentRepository $attachmentRepository;
    private TransactionAttachmentRepository $transactionAttachmentRepository;
    private TransactionRepository $transactionRepository;
    private string $storagePath;
    private int $accountId;
    private TriageMail $triageMail;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        \Core\File\FilePublicIds::useRepository(new \Core\File\FileRepository($this->pdo));
        FinanceTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
);

        $this->accountRepository = new AccountRepository($this->pdo, $encryption);
        $this->attachmentRepository = new AttachmentRepository($this->pdo, $encryption);
        $this->transactionAttachmentRepository = new TransactionAttachmentRepository($this->pdo);
        $this->transactionRepository = new TransactionRepository($this->pdo, $encryption);
        $checkpointRepository = new BalanceCheckpointRepository($this->pdo);
        $fiscalYearRepository = new FiscalYearRepository($this->pdo, new \Core\Config\ScoutYearService($this->pdo));
        $balanceService = new BalanceService($checkpointRepository, $this->transactionRepository);
        $categoryRepository = new CategoryRepository($this->pdo);
        $categoryRuleRepository = new \Modules\Finance\Repository\CategoryRuleRepository($this->pdo);
        $settingService = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $accountTransferCategoryService = new \Modules\Finance\Service\AccountTransferCategoryService(
            $categoryRepository, $categoryRuleRepository, $this->transactionRepository
        );
        $financeService = new FinanceService(
            $this->accountRepository, $categoryRepository, $fiscalYearRepository, $sectionService, $this->transactionRepository, $balanceService,
            $settingService, $categoryRuleRepository, $accountTransferCategoryService,
            new \Modules\Finance\Service\AccountVisibility(
                // No badge assigned in these fixtures, so the treasurer
                // rule is off and the module behaves exactly as it did
                // before it existed — which is what these tests assert.
                \Modules\Finance\Service\TreasurerScope::systemCaller()
            )
        );

        $this->storagePath = sys_get_temp_dir() . '/finance_receipt_controller_test_' . uniqid();
        $fileStorage = new EncryptedFileStorageService(new FileRepository($this->pdo), $encryption, $this->storagePath);
        $receiptService = new ReceiptService($this->attachmentRepository, $this->accountRepository, $this->transactionAttachmentRepository, $fileStorage, $this->transactionRepository);
        $extractionService = new ReceiptExtractionService(new SchedulerService(new SchedulerRepository($this->pdo)), null);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $moduleViews = dirname(__DIR__, 4) . '/modules/finance/views';
        $twig = TestTwig::create(['finance' => $moduleViews, 'inbound_mail']);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'intendant');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/finance/receipts');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        $this->triageMail = new TriageMail();
        $this->controller = new ReceiptController(
            $twig, $this->attachmentRepository, $this->transactionAttachmentRepository, $this->transactionRepository, $financeService,
            $receiptService,
            FinanceTestHelper::movementDescriptions($this->pdo, $encryption),
            $journalService,
            $this->triageMail,
            new \Modules\Finance\Repository\ReceiptMailSourceRepository($this->pdo),
            new \Modules\Finance\Service\ReceiptMatchProposalService(
                new \Modules\Finance\Repository\ReceiptMatchProposalRepository($this->pdo),
                $this->attachmentRepository,
                $this->transactionRepository,
                $receiptService,
                $journalService
            )
        );

        $this->accountId = $this->accountRepository->create('Compte', Account::TYPE_BANK, null, null, null, 'intendant');
        $this->accountRepository->updateStatus($this->accountId, Account::STATUS_ACTIVE);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'intendant@test.be', 'intendant');
    }

    protected function tearDown(): void
    {
        \Core\File\FilePublicIds::useRepository(null);
        AuthSession::logout();
        if (is_dir($this->storagePath)) {
            $this->removeDirectory($this->storagePath);
        }
    }

    private function removeDirectory(string $dir): void
    {
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }

    private function tmpPdfFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'receipt_test_');
        file_put_contents($path, '%PDF-1.4 fake receipt content');
        return $path;
    }

    private function uploadRequest(string $tmpPath, string $csrf, ?int $accountId = null): Request
    {
        return $this->uploadRequestMulti([$tmpPath], $csrf, $accountId);
    }

    /**
     * @param string[] $tmpPaths
     */
    private function uploadRequestMulti(array $tmpPaths, string $csrf, ?int $accountId = null): Request
    {
        $files = array_map(fn(string $path) => [
            'name' => basename($path),
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($path),
            'type' => 'application/pdf',
        ], $tmpPaths);

        return new RequestWithInput('POST', '/finance/receipts/new', [], [
            '_csrf_token' => $csrf,
            'account_id' => (string) ($accountId ?? $this->accountId),
        ], [], [], files: $files);
    }

    public function testUploadCreatesAttachmentAndRedirects(): void
    {
        $response = $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(1, $this->attachmentRepository->findActiveOrdered());
    }

    public function testUploadRejectsInvalidCsrfToken(): void
    {
        $this->csrfToken();
        $response = $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), 'bad-token'), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Votre session a expiré', $response->getBody());
        $this->assertCount(0, $this->attachmentRepository->findActiveOrdered());
    }

    public function testUploadRejectsUnknownAccount(): void
    {
        $response = $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken(), 9999), []);

        $this->assertStringContainsString('Compte invalide', $response->getBody());
        $this->assertCount(0, $this->attachmentRepository->findActiveOrdered());
    }

    public function testUploadAcceptsMultipleFilesInOneRequest(): void
    {
        $paths = [$this->tmpPdfFile(), $this->tmpPdfFile(), $this->tmpPdfFile()];

        $response = $this->controller->upload($this->uploadRequestMulti($paths, $this->csrfToken()), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(3, $this->attachmentRepository->findActiveOrdered());
    }

    public function testUploadRejectsMoreThanTenFilesInOneRequest(): void
    {
        $paths = array_map(fn() => $this->tmpPdfFile(), range(1, 11));

        $response = $this->controller->upload($this->uploadRequestMulti($paths, $this->csrfToken()), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('10 reçus', $response->getBody());
        $this->assertCount(0, $this->attachmentRepository->findActiveOrdered());
    }

    public function testUploadContinuesOnPartialFailure(): void
    {
        $goodPath = $this->tmpPdfFile();
        $badPath = tempnam(sys_get_temp_dir(), 'receipt_test_');
        file_put_contents($badPath, 'plain text content, not an allowed receipt format');

        $this->controller->upload($this->uploadRequestMulti([$goodPath, $badPath], $this->csrfToken()), []);

        $this->assertCount(1, $this->attachmentRepository->findActiveOrdered());
    }

    private function jsonRequest(string $method, string $path, array $data): Request
    {
        return new RequestWithInput($method, $path, [], [], [], [], json_encode($data));
    }

    public function testUploadFormDropZoneIsNotAFakeButtonAndItsInputIsLabelledAndFocusable(): void
    {
        // The drop zone used to be a div wearing role="button" and
        // tabindex="0", with Enter/Space handled by the page's own script.
        // The real control was the file input inside it, hidden with d-none
        // — which makes an element unfocusable, so the keyboard path went
        // through the fake button alone. An inline onKeyDown attribute could
        // never have replaced that script either: this site's CSP
        // (Core\Http\Response::buildCsp() sends script-src 'self'
        // 'nonce-…') refuses inline handlers.
        //
        // Now the input is the control it always was: labelled by the field
        // label, visually-hidden so it stays focusable, and opening its
        // picker on Enter and Space with no script at all. The markup is
        // the shared partials/drop_zone.html.twig (design.md §7.10), which
        // renders the attributes in its own order.
        $body = $this->controller->form(new Request('GET', '/finance/receipts/new', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('id="drop-zone"', $body);
        $this->assertStringNotContainsString('role="button"', $body);
        $this->assertStringContainsString('<label class="form-label small" for="receipt-files">', $body);
        $this->assertMatchesRegularExpression(
            '/<input\s+type="file"\s+class="visually-hidden"\s+id="receipt-files"/',
            $body
        );
    }

    public function testListShowsPendingReceipt(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);

        $response = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('En attente', $response->getBody());
    }

    /**
     * Where it came from and why (#1342, decision 8): a receipt that arrived
     * by e-mail says so in one line; one uploaded by hand says nothing.
     */
    public function testAReceiptFromTheMailSaysWhereItCameFrom(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        [$fromMail] = $this->attachmentRepository->findActiveOrdered();
        (new \Modules\Finance\Repository\ReceiptMailSourceRepository($this->pdo))->record(88, 55, $fromMail->id, 'iban');

        $body = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId], [], [], []), [])->getBody();

        $this->assertSame(1, substr_count($body, 'Arrivé par e-mail'));
        $this->assertStringContainsString('l&#039;IBAN du compte était cité', $body);
    }

    /**
     * A receipt filed unread from the general address says why nobody read
     * it (#1498): past the reader's count, or too big for it.
     */
    public function testAReceiptFiledUnreadSaysWhyNobodyReadIt(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        [$first, $second] = $this->attachmentRepository->findActiveOrdered();
        $sources = new ReceiptMailSourceRepository($this->pdo);
        $sources->record(88, 55, $first->id, ReceiptMailSourceRepository::REASON_TOO_MANY);
        $sources->record(89, 55, $second->id, ReceiptMailSourceRepository::REASON_TOO_LARGE);

        $request = new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId], [], [], []);
        $body = $this->controller->list($request, [])->getBody();

        $this->assertStringContainsString('non lu : trop de pièces dans le message', $body);
        $this->assertStringContainsString('non lu : fichier trop lourd pour être lu', $body);
    }

    public function testListFiltersToPendingOnly(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $pending = $this->attachmentRepository->findActiveOrdered()[0];
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachments = $this->attachmentRepository->findActiveOrdered();
        $associated = $attachments[0]->id === $pending->id ? $attachments[1] : $attachments[0];
        $this->transactionAttachmentRepository->associate($this->createTransaction(), $associated->id);

        $response = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId, 'pending' => '1'], [], [], []), []);

        $this->assertStringContainsString('data-receipt-id="' . $pending->id . '"', $response->getBody());
        $this->assertStringNotContainsString('data-receipt-id="' . $associated->id . '"', $response->getBody());
    }

    public function testListSearchFiltersByFilename(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $this->pdo->prepare('UPDATE finance_attachments SET original_filename = ? WHERE id = ?')->execute(['delhaize-facture.pdf', $attachment->id]);

        $matching = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId, 'q' => 'delhaize'], [], [], []), []);
        $nonMatching = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId, 'q' => 'colruyt'], [], [], []), []);

        $this->assertStringContainsString('delhaize-facture.pdf', $matching->getBody());
        $this->assertStringContainsString('Aucun reçu', $nonMatching->getBody());
    }

    public function testSearchActionReturnsPendingReceiptAsJson(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        // Amount is never entered at upload time — simulate what
        // Task\ExtractReceiptDataHandler's AI extraction would write.
        $this->attachmentRepository->updateSuggestedData($attachment->id, 12.5, null, Attachment::SUGGESTED_SOURCE_AI);

        $response = $this->controller->search(new Request('GET', '/finance/receipts/search', ['account_id' => (string) $this->accountId], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertCount(1, $data['receipts']);
        $this->assertTrue($data['receipts'][0]['is_pending']);
        $this->assertSame(12.5, $data['receipts'][0]['suggested_amount']);
        // Issue #1109: the script is handed the addresses, built by the
        // server from the file's opaque id — never the sequential file_id.
        $this->assertMatchesRegularExpression('#^/files/[A-Za-z0-9_-]{22}$#', $data['receipts'][0]['file_url']);
        // …and the thumbnail's names its rendering, so a browser holding
        // an older one (#1342's black thumbnails) asks again.
        $this->assertSame(
            $data['receipts'][0]['file_url'] . '/thumbnail?v=' . \Core\File\PdfThumbnailCache::RENDER_VERSION,
            $data['receipts'][0]['thumbnail_url']
        );
        $this->assertStringNotContainsString(
            '/files/' . $data['receipts'][0]['file_id'] . '/',
            $data['receipts'][0]['thumbnail_url']
        );
        $this->assertSame(1, $data['total']);
        $this->assertSame(1, $data['total_pages']);
    }

    public function testSearchActionFiltersToPendingOnly(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $this->transactionAttachmentRepository->associate($this->createTransaction(), $attachment->id);

        $response = $this->controller->search(new Request('GET', '/finance/receipts/search', ['account_id' => (string) $this->accountId, 'pending' => '1'], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertSame([], $data['receipts']);
    }

    public function testSearchActionPaginatesThirtyPerPage(): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes) VALUES ('a.pdf', 'a.pdf', 'application/pdf', 100)"
        );
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();

        for ($i = 0; $i < 31; $i++) {
            $this->attachmentRepository->create($this->accountId, $fileId, 'application/pdf', "facture-{$i}.pdf", null, null, null, 1);
        }

        $page1 = $this->controller->search(new Request('GET', '/finance/receipts/search', ['account_id' => (string) $this->accountId, 'page' => '1'], [], [], []), []);
        $page2 = $this->controller->search(new Request('GET', '/finance/receipts/search', ['account_id' => (string) $this->accountId, 'page' => '2'], [], [], []), []);

        $data1 = json_decode($page1->getBody(), true);
        $data2 = json_decode($page2->getBody(), true);

        $this->assertCount(30, $data1['receipts']);
        $this->assertCount(1, $data2['receipts']);
        $this->assertSame(2, $data1['total_pages']);
        $this->assertSame(31, $data1['total']);
    }

    public function testMovementsActionReturnsLinkedMovements(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $transactionId = $this->createTransaction();
        $this->transactionAttachmentRepository->associate($transactionId, $attachment->id);

        $response = $this->controller->movements(new Request('GET', '/finance/receipts/' . $attachment->id . '/movements', [], [], [], []), ['id' => (string) $attachment->id]);
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertCount(1, $data['movements']);
        $this->assertSame($transactionId, $data['movements'][0]['id']);
        $this->assertSame('x', $data['movements'][0]['label']);
    }

    public function testMovementsActionReturnsEmptyForPendingReceipt(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];

        $response = $this->controller->movements(new Request('GET', '/finance/receipts/' . $attachment->id . '/movements', [], [], [], []), ['id' => (string) $attachment->id]);
        $data = json_decode($response->getBody(), true);

        $this->assertSame([], $data['movements']);
    }

    public function testDeleteArchivesAttachment(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];

        $token = $this->csrfToken();
        $response = $this->controller->delete($this->jsonRequest('DELETE', '/finance/receipts/' . $attachment->id, ['_csrf_token' => $token]), ['id' => (string) $attachment->id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(0, $this->attachmentRepository->findActiveOrdered());
    }

    /**
     * A receipt no account claims is the unit's sorting pile, not an
     * unguarded row.
     *
     * requireVisibleAttachment() used to deny it outright, which was the
     * right fail-safe while only legacy data could produce one. It is now
     * ruled on by Service\AccountVisibility::isUnassignedReceiptVisibleTo()
     * — narrower than this page's floor when the `Trésorier` rule is on,
     * and falling back to the floor when it is off, which is what these
     * fixtures have (TreasurerScope::systemCaller()).
     *
     * The denial that must survive is the one below: the guard is
     * consulted, so a role under the floor is still refused.
     */
    public function testTheSortingPileIsSortableByWhoeverMaySeeIt(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $this->pdo->prepare('UPDATE finance_attachments SET account_id = NULL WHERE id = ?')->execute([$attachment->id]);

        $updated = $this->controller->update(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id, ['_csrf_token' => $this->csrfToken(), 'suggested_amount' => 5.0]),
            ['id' => (string) $attachment->id]
        );

        $this->assertSame(200, $updated->getStatusCode());
    }

    public function testTheSortingPileIsStillRefusedToARoleBelowTheFloor(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $this->pdo->prepare('UPDATE finance_attachments SET account_id = NULL WHERE id = ?')->execute([$attachment->id]);

        // Not the router's floor — the controller's own check. A receipt
        // with no account must never fall through with no authorization at
        // all, which is what it did before the rule existed.
        AuthSession::login(1, 'anime@test.be', 'identified');
        $token = $this->csrfToken();

        $deleted = $this->controller->delete(
            $this->jsonRequest('DELETE', '/finance/receipts/' . $attachment->id, ['_csrf_token' => $token]),
            ['id' => (string) $attachment->id]
        );
        $updated = $this->controller->update(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id, ['_csrf_token' => $token, 'suggested_amount' => 5.0]),
            ['id' => (string) $attachment->id]
        );

        // 404, the same answer as an unknown receipt (#219).
        $this->assertSame(404, $deleted->getStatusCode());
        $this->assertSame(404, $updated->getStatusCode());
        $this->assertCount(1, $this->attachmentRepository->findActiveOrdered(), 'the receipt must not have been archived');
    }

    public function testDeleteReturns400ForUnknownAttachment(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->delete($this->jsonRequest('DELETE', '/finance/receipts/9999', ['_csrf_token' => $token]), ['id' => '9999']);

        $this->assertSame(404, $response->getStatusCode());
    }

    private function createTransaction(): int
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        return $this->transactionRepository->create($this->accountId, $fiscalYearId, 'ref-' . uniqid(), '2026-10-01', 'x', -1.0, null, null, 'manual', null);
    }

    // ── La corbeille sur la page ────────────────────────────────────────

    public function testTheAccountPickerOffersTheSortingPileWithItsCount(): void
    {
        $this->givenAReceiptInTheSortingPile();

        $body = (string) $this->controller->list(
            new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId], [], [], []),
            []
        )->getBody();

        $this->assertStringContainsString('Compte inconnu (1)', $body);
    }

    public function testTheSortingPileIsAddressedByNameAndListsOnlyUnclaimedReceipts(): void
    {
        $piled = $this->givenAReceiptInTheSortingPile();
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);

        $body = (string) $this->controller->list(
            new Request('GET', '/finance/receipts', ['account_id' => 'unassigned'], [], [], []),
            []
        )->getBody();

        $this->assertStringContainsString('data-account-id="unassigned"', $body);
        $this->assertStringContainsString('data-receipt-id="' . $piled . '"', $body);
        $this->assertSame(1, substr_count($body, 'data-receipt-id='), 'the account\'s own receipt must not be listed here');
    }

    public function testThePileOffersNoAssociateButtonBecauseItHasNoMovements(): void
    {
        $this->givenAReceiptInTheSortingPile();

        $body = (string) $this->controller->list(
            new Request('GET', '/finance/receipts', ['account_id' => 'unassigned'], [], [], []),
            []
        )->getBody();

        // ReceiptService::associate() refuses a movement from another
        // account, and the pile is not one. Offering the button would offer
        // a gesture the server always refuses.
        $this->assertStringNotContainsString('associate-btn', $body);
        $this->assertStringContainsString('change-account-btn', $body);
    }

    public function testEveryReceiptOffersToChangeAccountEvenOnARealAccount(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);

        $body = (string) $this->controller->list(
            new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId], [], [], []),
            []
        )->getBody();

        $this->assertStringContainsString('change-account-btn', $body);
    }

    public function testTheSearchEndpointServesThePileWhenAskedForItByName(): void
    {
        $this->givenAReceiptInTheSortingPile();

        $response = $this->controller->search(
            new Request('GET', '/finance/receipts/search', ['account_id' => 'unassigned'], [], [], []),
            []
        );

        $payload = json_decode((string) $response->getBody(), true);
        $this->assertTrue($payload['success']);
        $this->assertCount(1, $payload['receipts']);
    }

    public function testTheSearchEndpointNeverFallsBackToThePile(): void
    {
        $this->givenAReceiptInTheSortingPile();

        // An unknown account must not quietly become « tous les reçus que
        // personne ne réclame ». The pile is reached by asking for it.
        $response = $this->controller->search(
            new Request('GET', '/finance/receipts/search', ['account_id' => '9999'], [], [], []),
            []
        );

        $payload = json_decode((string) $response->getBody(), true);
        $this->assertTrue($payload['success'], 'an unknown id falls back to the first visible ACCOUNT');
        $this->assertCount(0, $payload['receipts']);
    }

    public function testARoleThatMayNotSortThePileIsNotOfferedIt(): void
    {
        $this->givenAReceiptInTheSortingPile();
        AuthSession::login(1, 'anime@test.be', 'identified');

        $body = (string) $this->controller->list(
            new Request('GET', '/finance/receipts', ['account_id' => 'unassigned'], [], [], []),
            []
        )->getBody();

        $this->assertStringNotContainsString('Compte inconnu', $body);
    }

    /**
     * @return int the id of a receipt no account claims
     */
    private function givenAReceiptInTheSortingPile(): int
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $this->pdo->prepare('UPDATE finance_attachments SET account_id = NULL WHERE id = ?')->execute([$attachment->id]);

        return $attachment->id;
    }

    // ── Changer un reçu de compte ───────────────────────────────────────

    public function testChangingAccountMovesTheReceiptAndItsFileTogether(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];

        $target = $this->accountRepository->create('Éclaireurs', Account::TYPE_BANK, null, null, null, 'chief');
        $this->accountRepository->updateStatus($target, Account::STATUS_ACTIVE);

        // As the chef d'unité: the target's floor is above an intendant's,
        // which is exactly what makes the file's own floor observably move.
        AuthSession::login(1, 'chef@test.be', 'admin');

        $response = $this->controller->changeAccount(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/account', [
                'account_id' => $target,
                '_csrf_token' => $this->csrfToken(),
            ]),
            ['id' => (string) $attachment->id]
        );

        $this->assertSame(200, $response->getStatusCode());

        $moved = $this->attachmentRepository->findById($attachment->id);
        $this->assertNotNull($moved);
        $this->assertSame($target, $moved->accountId);

        // The row moving without its file is the failure that matters: the
        // OLD account's people would still be served the bytes (§8.70).
        $file = (new FileRepository($this->pdo))->findById($attachment->fileId);
        $this->assertNotNull($file);
        $this->assertSame($target, $file->ownerId);
        $this->assertSame('chief', $file->roleMin, "the file must take the new account's floor");
    }

    public function testChangingAccountDropsEveryMovementAssociation(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $this->transactionAttachmentRepository->associate($this->createTransaction(), $attachment->id);

        $target = $this->accountRepository->create('Éclaireurs', Account::TYPE_BANK, null, null, null, 'intendant');
        $this->accountRepository->updateStatus($target, Account::STATUS_ACTIVE);

        $response = $this->controller->changeAccount(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/account', [
                'account_id' => $target,
                '_csrf_token' => $this->csrfToken(),
            ]),
            ['id' => (string) $attachment->id]
        );

        // Not a preference: associate() guarantees a receipt and its
        // movements share an account, and moving the receipt is exactly
        // what would break that guarantee.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, json_decode((string) $response->getBody(), true)['associations_dropped']);
        $this->assertSame([], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachment->id));
    }

    public function testMovingAReceiptToTheAccountItIsAlreadyOnKeepsItsAssociations(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $transactionId = $this->createTransaction();
        $this->transactionAttachmentRepository->associate($transactionId, $attachment->id);

        $response = $this->controller->changeAccount(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/account', [
                'account_id' => $this->accountId,
                '_csrf_token' => $this->csrfToken(),
            ]),
            ['id' => (string) $attachment->id]
        );

        // A no-op move must not destroy a filing in exchange for nothing.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([$transactionId], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachment->id));
    }

    public function testAReceiptCanBeSentBackToTheSortingPile(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];

        $response = $this->controller->changeAccount(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/account', [
                'account_id' => 'unassigned',
                '_csrf_token' => $this->csrfToken(),
            ]),
            ['id' => (string) $attachment->id]
        );

        $this->assertSame(200, $response->getStatusCode());

        $moved = $this->attachmentRepository->findById($attachment->id);
        $this->assertNotNull($moved);
        $this->assertNull($moved->accountId);

        $file = (new FileRepository($this->pdo))->findById($attachment->fileId);
        $this->assertNotNull($file);
        $this->assertSame(\Modules\Finance\File\FinanceAccountOwnershipChecker::UNASSIGNED_OWNER_ID, $file->ownerId);
    }

    public function testChangingAccountRefusesATargetTheCallerMayNotUse(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];

        // Above this intendant's floor. Authorizing only the receipt would
        // let them file it onto an account they cannot see and then read
        // that account's movements back through movements(), which
        // authorizes against the receipt alone.
        $target = $this->accountRepository->create('Direction', Account::TYPE_BANK, null, null, null, 'admin');
        $this->accountRepository->updateStatus($target, Account::STATUS_ACTIVE);

        $response = $this->controller->changeAccount(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/account', [
                'account_id' => $target,
                '_csrf_token' => $this->csrfToken(),
            ]),
            ['id' => (string) $attachment->id]
        );

        $this->assertSame(404, $response->getStatusCode());

        $unmoved = $this->attachmentRepository->findById($attachment->id);
        $this->assertNotNull($unmoved);
        $this->assertSame($this->accountId, $unmoved->accountId);
    }

    public function testChangingAccountRefusesAnUnknownAccount(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];

        $response = $this->controller->changeAccount(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/account', [
                'account_id' => 9999,
                '_csrf_token' => $this->csrfToken(),
            ]),
            ['id' => (string) $attachment->id]
        );

        // "No such account" and "not yours" answer the same thing, so a
        // caller never learns which accounts exist (SECURITY.md §3).
        $this->assertSame(404, $response->getStatusCode());
    }

    public function testChangingAccountNeedsAValidCsrfToken(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];

        $response = $this->controller->changeAccount(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/account', [
                'account_id' => $this->accountId,
                '_csrf_token' => 'bad-token',
            ]),
            ['id' => (string) $attachment->id]
        );

        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function testAssociateLinksReceiptToMovement(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $transactionId = $this->createTransaction();

        $token = $this->csrfToken();
        $response = $this->controller->associate(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/associate', ['transaction_ids' => [$transactionId], '_csrf_token' => $token]),
            ['id' => (string) $attachment->id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([$transactionId], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachment->id));
    }

    public function testDissociateRemovesLink(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $transactionId = $this->createTransaction();
        $this->transactionAttachmentRepository->associate($transactionId, $attachment->id);

        $token = $this->csrfToken();
        $response = $this->controller->dissociate(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/dissociate', ['transaction_id' => $transactionId, '_csrf_token' => $token]),
            ['id' => (string) $attachment->id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachment->id));
    }

    public function testReplaceArchivesOldCreatesNewAndRedirects(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $original = $this->attachmentRepository->findActiveOrdered()[0];

        $tmp = $this->tmpPdfFile();
        $request = new RequestWithInput(
            'POST',
            '/finance/receipts/' . $original->id . '/replace',
            [],
            ['_csrf_token' => $this->csrfToken()],
            [],
            [],
            file: ['tmp_name' => $tmp, 'name' => 'v2.pdf', 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)],
        );

        $response = $this->controller->replace($request, ['id' => (string) $original->id]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('archived', $this->attachmentRepository->findById($original->id)->status);
        $this->assertCount(1, $this->attachmentRepository->findActiveOrdered());
    }

    private function replaceRequest(int $attachmentId, string $tmpPath): Request
    {
        return new RequestWithInput(
            'POST',
            '/finance/receipts/' . $attachmentId . '/replace',
            [],
            ['_csrf_token' => $this->csrfToken()],
            [],
            [],
            file: ['tmp_name' => $tmpPath, 'name' => 'v2.pdf', 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmpPath)],
        );
    }

    private function countRows(string $sql): int
    {
        return (int) $this->pdo->query($sql)->fetchColumn();
    }

    public function testReplacingWithAFileThatIsNotAReceiptShowsTheRefusalAndKeepsTheOriginal(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $original = $this->attachmentRepository->findActiveOrdered()[0];
        $filesBefore = $this->countRows('SELECT COUNT(*) FROM files');
        $tmp = tempnam(sys_get_temp_dir(), 'receipt_test_');
        file_put_contents($tmp, "Ceci n'est pas un reçu.\n");

        $response = $this->controller->replace(
            $this->replaceRequest($original->id, $tmp),
            ['id' => (string) $original->id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Type de fichier non autorisé : text/plain.', $response->getBody());
        $this->assertStringContainsString('/finance/receipts/' . $original->id . '/replace', $response->getBody());
        $this->assertSame('active', $this->attachmentRepository->findById($original->id)->status);
        $this->assertSame(1, $this->countRows('SELECT COUNT(*) FROM finance_attachments'));
        $this->assertSame($filesBefore, $this->countRows('SELECT COUNT(*) FROM files'));
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM event_log WHERE event_type = 'receipt_replaced'"));
    }

    /**
     * The sorting pile's grid offers « Remplacer », and a receipt with no
     * account can be replaced (#1226, the maintainer's decision): it used to
     * be refused under the message of a receipt that does not exist, although
     * it is right there. The replacement stays in the pile.
     */
    public function testAReceiptOfTheSortingPileCanBeReplacedAndStaysInThePile(): void
    {
        $id = $this->givenAReceiptInTheSortingPile();

        $response = $this->controller->replace($this->replaceRequest($id, $this->tmpPdfFile()), ['id' => (string) $id]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('archived', $this->attachmentRepository->findById($id)->status);
        $active = $this->attachmentRepository->findActiveOrdered();
        $this->assertCount(1, $active);
        $this->assertNull($active[0]->accountId, 'the replacement is still in the sorting pile');
        $this->assertSame($id, $active[0]->parentAttachmentId);
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) FROM event_log WHERE event_type = 'receipt_replaced'"));
    }

    public function testAssociatingAMovementOfAnotherAccountIsRefusedAndLinksNothing(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];
        $ownTransactionId = $this->createTransaction();
        $otherAccountId = $this->accountRepository->create('Autre', Account::TYPE_BANK, null, null, null, 'intendant');
        $foreignTransactionId = $this->transactionRepository->create(
            $otherAccountId,
            (int) $this->pdo->query('SELECT id FROM scout_years LIMIT 1')->fetchColumn(),
            'ref-other',
            '2026-10-02',
            'y',
            -2.0,
            null,
            null,
            'manual',
            null
        );

        $response = $this->controller->associate(
            $this->jsonRequest('POST', '/finance/receipts/' . $attachment->id . '/associate', [
                'transaction_ids' => [$ownTransactionId, $foreignTransactionId],
                '_csrf_token' => $this->csrfToken(),
            ]),
            ['id' => (string) $attachment->id]
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'Ce mouvement appartient à un autre compte que le reçu.'],
            json_decode($response->getBody(), true)
        );
        // Rejected as a whole: not even the movement of its own account.
        $this->assertSame([], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachment->id));
        $this->assertSame(
            0,
            $this->countRows("SELECT COUNT(*) FROM event_log WHERE event_type = 'receipt_associated'")
        );
    }

    public function testMutationsRejectAttachmentBelowRoleFloor(): void
    {
        $this->controller->upload($this->uploadRequest($this->tmpPdfFile(), $this->csrfToken()), []);
        $attachment = $this->attachmentRepository->findActiveOrdered()[0];

        $adminAccountId = $this->accountRepository->create('Compte admin', Account::TYPE_BANK, null, null, null, 'admin');
        $this->pdo->prepare('UPDATE finance_attachments SET account_id = ? WHERE id = ?')->execute([$adminAccountId, $attachment->id]);

        $token = $this->csrfToken();
        $response = $this->controller->delete($this->jsonRequest('DELETE', '/finance/receipts/' . $attachment->id, ['_csrf_token' => $token]), ['id' => (string) $attachment->id]);

        // 404, the same answer as an unknown receipt (#219).
        $this->assertSame(404, $response->getStatusCode());
    }
    // ── « Courrier à trier » (§8.59bis) ─────────────────────────────────

    public function testThePropositionsOfTheSessionsAccountsAreOfferedAboveTheReceipts(): void
    {
        $reference = \Modules\Finance\Mail\FinanceMessageConsumer::referenceFor($this->accountId);
        $this->triageMail->messages = [$this->mailedInvoice(31)];
        $this->triageMail->candidates = [31 => [new \Modules\InboundMail\Api\MessageCandidate(
            $reference, 'Compte', 'iban_in_body', "Le message cite l'IBAN de ce compte.", 0, 5, 'finance'
        )]];

        $html = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId], [], [], []), [])->getBody();

        $this->assertStringContainsString('Courrier à trier (1)', $html);
        $this->assertStringContainsString('Facture Trakks', $html);
        $this->assertStringContainsString('/finance/receipts/courrier/31/confirmation', $html);
        // The accounts this session may see, and the sorting pile it may
        // sort (these fixtures run as the system caller) — nothing else.
        $this->assertSame(
            [$reference, \Modules\Finance\Mail\FinanceMessageConsumer::REFERENCE_UNKNOWN],
            $this->triageMail->askedReferences
        );
    }

    public function testConfirmingAPropositionGoesThroughTheScopedApiAsThisPerson(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $response = $this->controller->confirmMailProposition(
            new Request('POST', '/finance/receipts/courrier/31/confirmation', [], ['candidate_id' => '5', '_csrf_token' => $token], [], []),
            ['id' => '31']
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            [
                'finance',
                [
                    \Modules\Finance\Mail\FinanceMessageConsumer::referenceFor($this->accountId),
                    \Modules\Finance\Mail\FinanceMessageConsumer::REFERENCE_UNKNOWN,
                ],
                31,
                5,
                1,
            ],
            $this->triageMail->confirmed
        );
    }

    public function testWithoutAnyPropositionTheReceiptsPageSaysNothingAboutMail(): void
    {
        $html = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('Courrier à trier', $html);
    }

    // ── Rapprochements proposés (#1526) ─────────────────────────────────

    /**
     * A receipt from the mail nobody vouched for, and the movement finance
     * found for it: offered in « Courrier à trier » with the movement, to
     * confirm or refuse. The movement is described without the receipt.
     */
    public function testAProposedMatchIsOfferedWithItsMovement(): void
    {
        $proposalId = $this->givenAProposedMatch();

        $html = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => (string) $this->accountId], [], [], []), [])->getBody();

        $this->assertStringContainsString('Courrier à trier (1)', $html);
        $this->assertStringContainsString('/finance/receipts/rapprochement/' . $proposalId . '/confirmation', $html);
        $this->assertStringContainsString('/finance/receipts/rapprochement/' . $proposalId . '/rejet', $html);
        $this->assertStringContainsString('Mouvement proposé', $html);
        $this->assertStringContainsString('02/10/2026', $html);
        $this->assertStringContainsString('Trouvé par le montant et la date', $html);
    }

    public function testConfirmingAProposedMatchAssociatesTheReceiptAndFilesIt(): void
    {
        $proposalId = $this->givenAProposedMatch();
        $receiptId = (int) $this->pdo->query('SELECT attachment_id FROM finance_receipt_match_proposals')->fetchColumn();

        $response = $this->controller->confirmMatchProposal(
            new Request('POST', '/finance/receipts/rapprochement/' . $proposalId . '/confirmation', [], ['_csrf_token' => $this->csrfToken()], [], []),
            ['id' => (string) $proposalId]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(1, $this->transactionAttachmentRepository->findTransactionIdsForAttachment($receiptId));
        $this->assertSame($this->accountId, $this->attachmentRepository->findById($receiptId)?->accountId);
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) FROM event_log WHERE event_type = 'receipt_match_confirmed' AND user_account_id = 1"));
    }

    public function testRefusingAProposedMatchLeavesTheReceiptWhereItWas(): void
    {
        $proposalId = $this->givenAProposedMatch();
        $receiptId = (int) $this->pdo->query('SELECT attachment_id FROM finance_receipt_match_proposals')->fetchColumn();

        $response = $this->controller->refuseMatchProposal(
            new Request('POST', '/finance/receipts/rapprochement/' . $proposalId . '/rejet', [], ['_csrf_token' => $this->csrfToken()], [], []),
            ['id' => (string) $proposalId]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($receiptId));
        $this->assertNull($this->attachmentRepository->findById($receiptId)?->accountId);
        $this->assertSame('refused', $this->pdo->query('SELECT status FROM finance_receipt_match_proposals')->fetchColumn());
    }

    public function testAnAnswerWithoutAValidCsrfTokenChangesNothing(): void
    {
        $proposalId = $this->givenAProposedMatch();
        $this->csrfToken();

        $this->controller->confirmMatchProposal(
            new Request('POST', '/finance/receipts/rapprochement/' . $proposalId . '/confirmation', [], ['_csrf_token' => 'bad'], [], []),
            ['id' => (string) $proposalId]
        );

        $this->assertSame('proposed', $this->pdo->query('SELECT status FROM finance_receipt_match_proposals')->fetchColumn());
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM finance_transaction_attachments'));
    }

    /** While a movement found for it waits, the card does not say « aucun mouvement trouvé ». */
    public function testAReceiptWithAProposalWaitingIsNotSaidToHaveNoMovement(): void
    {
        $this->givenAProposedMatch();
        $this->pdo->exec("UPDATE finance_attachments SET matching_ai_attempted_at = '2026-10-02 10:00:00'");

        $html = $this->controller->list(new Request('GET', '/finance/receipts', ['account_id' => 'unassigned'], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('IA : aucun mouvement trouvé', $html);
    }

    private function givenAProposedMatch(): int
    {
        FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $movementId = $this->transactionRepository->create(
            $this->accountId, 1, 'ref-' . uniqid(), '2026-10-02', 'Paiement', -250.0, null, null, 'import', null
        );
        $this->pdo->exec(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min)
             VALUES ('finance/receipts/proposed.pdf', 'facture.pdf', 'application/pdf', 100, 'intendant')"
        );
        $receiptId = $this->attachmentRepository->create(
            null, (int) $this->pdo->lastInsertId(), 'application/pdf', 'facture.pdf', 250.0, '2026-10-01', null, null,
            matchRequiresConfirmation: true
        );
        $repository = new \Modules\Finance\Repository\ReceiptMatchProposalRepository($this->pdo);
        $repository->propose($receiptId, $movementId, 'rules');

        return (int) $this->pdo->query('SELECT id FROM finance_receipt_match_proposals')->fetchColumn();
    }

    private function mailedInvoice(int $id): \Modules\InboundMail\Api\InboundMessage
    {
        return new \Modules\InboundMail\Api\InboundMessage(
            id: $id,
            mailboxId: 1,
            consumerId: '',
            businessReference: '',
            linkOrigin: \Modules\InboundMail\Api\LinkOrigin::MANUAL,
            subject: 'Facture Trakks',
            fromEmail: 'compta@trakks.be',
            fromName: 'Trakks',
            messageId: 'x@y',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            bodyText: 'Veuillez trouver la facture ci-jointe.',
            bodyHtml: ''
        );
    }
}

/**
 * An `inbound_mail` that hands the receipts page what the test put in it,
 * and records what the page asked.
 *
 * @internal
 */
final class TriageMail implements \Modules\InboundMail\Api\InboundMailInterface
{
    use \Tests\Modules\InboundMail\InertInboundMail;

    /** @var \Modules\InboundMail\Api\InboundMessage[] */
    public array $messages = [];

    /** @var array<int, \Modules\InboundMail\Api\MessageCandidate[]> */
    public array $candidates = [];

    /** @var string[] */
    public array $askedReferences = [];

    /** @var array<int, mixed> */
    public array $confirmed = [];

    public function findForTriage(
        string $consumerId,
        array $ownReferences,
        int $limit = 50,
        bool $dismissed = false,
        bool $ownReferencesOnly = false
    ): array {
        $this->askedReferences = $ownReferences;

        return $this->messages;
    }

    public function findCandidatesFor(string $consumerId, array $messageIds): array
    {
        return $this->candidates;
    }

    public function confirmCandidate(
        string $consumerId,
        array $ownReferences,
        int $messageId,
        int $candidateId,
        ?int $userAccountId = null
    ): bool {
        $this->confirmed = [$consumerId, $ownReferences, $messageId, $candidateId, $userAccountId];

        return true;
    }
}
