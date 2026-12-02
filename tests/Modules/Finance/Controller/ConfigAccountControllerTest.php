<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\RecentAuthentication;
use Modules\Finance\Service\OpenPaymentRequests;
use Modules\Finance\Service\PaymentDetailsChangeAttentionProvider;
use Core\Security\EncryptionService;
use Modules\Finance\Controller\ConfigAccountController;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\CategoryRuleRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AccountTransferCategoryService;
use Modules\Finance\Service\AccountVisibility;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\TreasurerScope;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\TestTwig;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * « Configuration > Finance > Comptes » — the weakest-covered
 * configuration page in the repository, measured at 15 %.
 *
 * Most of what a configuration page does is dull, and dull is exactly why
 * it goes untested: somebody types a name, it is saved, the page reloads.
 * One thing here is not dull, and it is the reason this file exists.
 *
 * **A receipt's file inherits its account's `role_min_view` at upload
 * time.** So the day an admin raises that floor — « les reçus de ce
 * compte ne se voient plus qu'à partir de chef » — every receipt already
 * uploaded has to follow. If it does not, the page reports the change,
 * shows the new floor, and the old receipts go on enforcing the old one:
 * a permission change that looks applied and is not, which is the worst
 * shape a permission bug can take.
 *
 * The rest is the ordinary contract of a JSON auto-save endpoint, and it
 * is here because a configuration page that fails a save silently is a
 * setting somebody believes they changed.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ConfigAccountControllerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private AccountRepository $accountRepository;
    private AttachmentRepository $attachmentRepository;
    private FileRepository $fileRepository;
    private ConfigAccountController $controller;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $connection = Connection::withPdo($this->pdo);
        $this->accountRepository = new AccountRepository($this->pdo, $this->encryption);
        $this->attachmentRepository = new AttachmentRepository($this->pdo, $this->encryption);
        $this->fileRepository = new FileRepository($this->pdo);

        $categoryRepository = new CategoryRepository($this->pdo);
        $categoryRuleRepository = new CategoryRuleRepository($this->pdo);
        $transactionRepository = new TransactionRepository($this->pdo, $this->encryption);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
);

        $financeService = new FinanceService(
            $this->accountRepository,
            $categoryRepository,
            new FiscalYearRepository($this->pdo, new ScoutYearService($this->pdo)),
            $sectionService,
            $transactionRepository,
            new BalanceService(new BalanceCheckpointRepository($this->pdo), $transactionRepository),
            new SettingService(new SettingRepository($this->pdo)),
            $categoryRuleRepository,
            new AccountTransferCategoryService($categoryRepository, $categoryRuleRepository, $transactionRepository),
            new AccountVisibility(TreasurerScope::systemCaller())
        );

        $this->controller = new ConfigAccountController(
            $this->twig(),
            $financeService,
            $sectionService,
            $this->attachmentRepository,
            $this->fileRepository,
            new JournalService(new JournalRepository($this->pdo)),
            new \Modules\Finance\Repository\CampaignRepository($this->pdo)
        );

        AuthSession::login(1, 'tresorier@example.be', 'admin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    // ── the permission floor that must follow ─────────────────────────

    /**
     * The property the controller's own docblock singles out: an
     * already-uploaded receipt must not keep enforcing a floor its
     * account no longer has.
     */
    public function testRaisingAnAccountsFloorRaisesItOnTheReceiptsAlreadyUploaded(): void
    {
        $accountId = $this->createAccount('Compte unité', 'intendant');
        $fileId = $this->attachReceiptFile($accountId, 'intendant');

        $this->save([
            'action' => 'update',
            'id' => $accountId,
            'name' => 'Compte unité',
            'account_type' => Account::TYPE_BANK,
            'role_min_view' => 'chief',
        ]);

        $this->assertSame('chief', $this->roleMinOf($fileId));
    }

    public function testLoweringItLowersThemToo(): void
    {
        $accountId = $this->createAccount('Compte unité', 'chief');
        $fileId = $this->attachReceiptFile($accountId, 'chief');

        $this->save([
            'action' => 'update',
            'id' => $accountId,
            'name' => 'Compte unité',
            'account_type' => Account::TYPE_BANK,
            'role_min_view' => 'intendant',
        ]);

        $this->assertSame('intendant', $this->roleMinOf($fileId));
    }

    public function testAReceiptOfAnotherAccountIsLeftAlone(): void
    {
        $mine = $this->createAccount('Compte unité', 'intendant');
        $other = $this->createAccount('Compte section', 'intendant');
        $otherFile = $this->attachReceiptFile($other, 'intendant');

        $this->save([
            'action' => 'update',
            'id' => $mine,
            'name' => 'Compte unité',
            'account_type' => Account::TYPE_BANK,
            'role_min_view' => 'admin',
        ]);

        $this->assertSame('intendant', $this->roleMinOf($otherFile));
    }

    /**
     * Issue #1111: a campaign's source workbook is the account's other
     * file, under the same rule — its floor follows the account's too, and
     * another account's workbook stays where it was.
     */
    public function testAnAccountsFloorFollowsOnItsCampaignWorkbooks(): void
    {
        $accountId = $this->createAccount('Compte unité', 'intendant');
        $other = $this->createAccount('Compte section', 'intendant');
        $workbook = $this->campaignWorkbook($accountId, 'intendant');
        $otherWorkbook = $this->campaignWorkbook($other, 'intendant');

        $this->save([
            'action' => 'update',
            'id' => $accountId,
            'name' => 'Compte unité',
            'account_type' => Account::TYPE_BANK,
            'role_min_view' => 'admin',
        ]);

        $this->assertSame('admin', $this->roleMinOf($workbook));
        $this->assertSame('intendant', $this->roleMinOf($otherWorkbook));
    }

    // ── the ordinary contract of an auto-save endpoint ────────────────

    public function testCreatingAnAccountSavesItAndSaysWhichOne(): void
    {
        $response = $this->save([
            'action' => 'create',
            'name' => 'Caisse camp',
            'account_type' => Account::TYPE_CASH,
            'role_min_view' => 'intendant',
        ]);

        $answer = json_decode($response->getBody(), true);
        $this->assertTrue($answer['success']);
        $this->assertSame('Caisse camp', $this->accountRepository->findById((int) $answer['account_id'])->name);
    }

    public function testARefusedSaveSaysWhySoTheFormCanShowIt(): void
    {
        $response = $this->save([
            'action' => 'create',
            'name' => '',
            'account_type' => Account::TYPE_CASH,
            'role_min_view' => 'intendant',
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $answer = json_decode($response->getBody(), true);
        $this->assertFalse($answer['success']);
        $this->assertNotSame('', (string) $answer['error'], 'A save that fails silently is a setting somebody believes they changed.');
    }

    public function testAnUnknownActionIsRefusedRatherThanGuessed(): void
    {
        $response = $this->save(['action' => 'supprimer-tout', 'id' => 1]);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testABodyThatIsNotJsonIsRefused(): void
    {
        $this->createAccount('Compte unité', 'intendant');
        $before = DatabaseTestHelper::snapshot($this->pdo);

        $request = new RequestWithInput('POST', '/config/finance/accounts', [], [], [], [], 'pas du json');

        $response = $this->controller->save($request, []);

        $this->assertSame(400, $response->getStatusCode());
        // The refusal AND what it protects: a 400 rendered after the write
        // reads exactly like this one, so the status code alone says
        // nothing about what the request left behind (issue #387).
        //
        // The WHOLE database, not the fields of the account seeded above.
        // A body that does not decode leaves `$data` empty, and
        // `ConfigAccountController::save()` defaults the action to
        // `create` — so the only write a malformed body can reach is an
        // INSERT of a new account, which no comparison of that one row's
        // fields could ever see. Asserting the fields would have repeated,
        // in the fix, the exact gap issue #387 is about.
        $this->assertSame($before, DatabaseTestHelper::snapshot($this->pdo));
    }

    public function testASaveWithoutACsrfTokenCreatesNothing(): void
    {
        $payload = [
            'action' => 'create',
            'name' => 'Compte pirate',
            'account_type' => Account::TYPE_CASH,
            'role_min_view' => 'intendant',
        ];
        $request = new RequestWithInput('POST', '/config/finance/accounts', [], $payload, [], [], (string) json_encode($payload));

        $this->controller->save($request, []);

        $this->assertSame([], $this->accountNames());
    }

    // ── archiving, not deleting ───────────────────────────────────────

    /**
     * Money that moved through an account does not stop having moved
     * through it: an account leaves the pickers, it does not leave the
     * history.
     */
    public function testDeactivatingAnAccountKeepsIt(): void
    {
        $accountId = $this->createAccount('Ancien compte', 'intendant');

        $this->save(['action' => 'deactivate', 'id' => $accountId]);

        $this->assertSame(Account::STATUS_INACTIVE, $this->accountRepository->findById($accountId)->status);
        $this->assertContains('Ancien compte', $this->accountNames());
    }

    public function testAnAccountCanBeBroughtBack(): void
    {
        $accountId = $this->createAccount('Compte saisonnier', 'intendant');
        $this->save(['action' => 'deactivate', 'id' => $accountId]);

        $this->save(['action' => 'activate', 'id' => $accountId]);

        $this->assertSame(Account::STATUS_ACTIVE, $this->accountRepository->findById($accountId)->status);
    }

    // ── the journal ───────────────────────────────────────────────────

    public function testEachChangeLeavesATraceNamingTheAccountAndItsAuthor(): void
    {
        $this->save([
            'action' => 'create',
            'name' => 'Caisse camp',
            'account_type' => Account::TYPE_CASH,
            'role_min_view' => 'intendant',
        ]);

        $entries = (new JournalRepository($this->pdo))->search();
        $this->assertCount(1, $entries);
        $this->assertSame('account_created', $entries[0]['event_type']);
        $this->assertSame(1, (int) $entries[0]['user_account_id']);
    }

    // ── the page ──────────────────────────────────────────────────────

    public function testThePageListsTheAccountsThatExist(): void
    {
        $this->createAccount('Compte unité', 'intendant');

        $body = $this->controller
            ->index(new Request('GET', '/config/finance/accounts', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString('Compte unité', $body);
    }

    // ── where the payments go (issue #1544) ───────────────────────────

    private const IBAN = 'BE68539007547034';
    private const OTHER_IBAN = 'BE71096123456769';

    /** A new IBAN: a `security` line that never carries the value, and the attention point. */
    public function testChangingTheIbanIsJournaledAtSecurityLevelWithoutTheValue(): void
    {
        $accountId = $this->accountWithIban('Compte unité');

        $response = $this->save($this->update($accountId, 'Compte unité', self::OTHER_IBAN, 'Unité Saint-Jean'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::OTHER_IBAN, $this->accountRepository->findById($accountId)?->iban);
        $row = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'account_payment_details_changed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('security', $row['level']);
        $this->assertStringContainsString('IBAN modifié : oui', $row['description']);
        $this->assertStringContainsString('titulaire modifié : non', $row['description']);
        foreach ([self::IBAN, self::OTHER_IBAN, '0961', '5390'] as $value) {
            $this->assertStringNotContainsString($value, $row['description'] . $row['context']);
        }
        $this->assertSame(0, $this->countEvents('account_updated'));

        $points = $this->attentionPoints();
        $this->assertCount(1, $points);
        $this->assertStringContainsString("L'IBAN d'un compte de finances a été modifié", $points[0]->title);
    }

    /** A new holder alone is the same kind of change. */
    public function testChangingTheHolderIsAChangeOfPaymentDetailsToo(): void
    {
        $accountId = $this->accountWithIban('Compte unité');

        $this->save($this->update($accountId, 'Compte unité', self::IBAN, 'Quelqu\'un d\'autre'));

        $this->assertSame(1, $this->countEvents('account_payment_details_changed'));
        $points = $this->attentionPoints();
        $this->assertStringStartsWith('Le titulaire', $points[0]->title);
    }

    /** Renaming the account, or the same IBAN written with spaces, stays an ordinary line. */
    public function testANameChangeAloneStaysAnOrdinaryLine(): void
    {
        $accountId = $this->accountWithIban('Compte unité');
        $_SESSION['_auth']['authenticated_at'] = time() - RecentAuthentication::WINDOW_SECONDS - 1;

        $response = $this->save(
            $this->update($accountId, 'Compte de l\'unité', 'BE68 5390 0754 7034', 'Unité Saint-Jean')
        );

        $this->assertSame(200, $response->getStatusCode(), 'no recent login needed');
        $this->assertSame(1, $this->countEvents('account_updated'));
        $this->assertSame(0, $this->countEvents('account_payment_details_changed'));
        $this->assertSame([], $this->attentionPoints());
    }

    /** A first IBAN given to a draft account is its setup, not a change. */
    public function testAFirstIbanIsNotAChange(): void
    {
        $accountId = $this->createAccount('Compte neuf', 'intendant');

        $this->save($this->update($accountId, 'Compte neuf', self::IBAN, 'Unité Saint-Jean'));

        $this->assertSame(0, $this->countEvents('account_payment_details_changed'));
    }

    /**
     * Only a DRAFT's first IBAN is its setup (claude[bot] on #1669): an
     * active account whose IBAN was cleared, then given a new one, is
     * asked for a recent login and leaves a `security` line like any change.
     */
    public function testANewIbanOnAnActiveAccountWithoutOneIsAChange(): void
    {
        $accountId = $this->createAccount('Compte vidé', 'intendant');
        $this->accountRepository->updateStatus($accountId, Account::STATUS_ACTIVE);
        $_SESSION['_auth']['authenticated_at'] = time() - RecentAuthentication::WINDOW_SECONDS - 1;

        $stale = $this->save($this->update($accountId, 'Compte vidé', self::OTHER_IBAN, 'Unité Saint-Jean'));

        $this->assertSame(403, $stale->getStatusCode());
        $this->assertNull($this->accountRepository->findById($accountId)?->iban);

        $_SESSION['_auth']['authenticated_at'] = time();
        $fresh = $this->save($this->update($accountId, 'Compte vidé', self::OTHER_IBAN, 'Unité Saint-Jean'));

        $this->assertSame(200, $fresh->getStatusCode());
        $this->assertSame(1, $this->countEvents('account_payment_details_changed'));
        $this->assertStringStartsWith("L'IBAN et le titulaire", $this->attentionPoints()[0]->title);
    }

    /** A login older than the window is sent to log in again, and nothing changes. */
    public function testChangingTheIbanAsksForARecentLogin(): void
    {
        $accountId = $this->accountWithIban('Compte unité');
        $_SESSION['_auth']['authenticated_at'] = time() - RecentAuthentication::WINDOW_SECONDS - 1;

        $response = $this->save($this->update($accountId, 'Compte unité', self::OTHER_IBAN, 'Unité Saint-Jean'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertArrayHasKey('reauth_url', json_decode($response->getBody(), true));
        $this->assertSame(self::IBAN, $this->accountRepository->findById($accountId)?->iban);
        $this->assertSame(0, $this->countEvents('account_payment_details_changed'));
    }

    /**
     * With payment requests still open, the server asks once more and says
     * how many follow the new IBAN; only the confirmed request saves.
     */
    public function testChangingTheIbanWithOpenRequestsNeedsASecondConfirmation(): void
    {
        $accountId = $this->accountWithIban('Compte unité');
        $open = $this->createStub(OpenPaymentRequests::class);
        $open->method('countOnAccount')->willReturn(3);
        (new \ReflectionProperty(ConfigAccountController::class, 'openPaymentRequests'))
            ->setValue($this->controller, $open);

        $first = $this->save($this->update($accountId, 'Compte unité', self::OTHER_IBAN, 'Unité Saint-Jean'));

        $this->assertSame(409, $first->getStatusCode());
        $answer = json_decode($first->getBody(), true);
        $this->assertTrue($answer['confirm_required']);
        $this->assertSame(3, $answer['open_payment_requests']);
        $this->assertStringContainsString('3 demande(s) de paiement', $answer['error']);
        $this->assertSame(self::IBAN, $this->accountRepository->findById($accountId)?->iban);

        $confirmed = $this->save(
            $this->update($accountId, 'Compte unité', self::OTHER_IBAN, 'Unité Saint-Jean')
                + ['confirm_payment_details' => true]
        );

        $this->assertSame(200, $confirmed->getStatusCode());
        $this->assertSame(self::OTHER_IBAN, $this->accountRepository->findById($accountId)?->iban);
        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'account_payment_details_changed'"
        )->fetchColumn(), true);
        $this->assertSame(3, $context['open_payment_requests']);
    }

    /**
     * A journal line that cannot be written undoes the change it reports
     * (CodeRabbit on #1669): the IBAN stays as it was, so the retry still
     * sees a change and leaves both the `security` line and the point.
     */
    public function testAJournalFailureUndoesTheChangeAndTheRetryIsStillTraced(): void
    {
        $accountId = $this->accountWithIban('Compte unité');
        $failingOnce = new class ($this->pdo) extends JournalRepository {
            public bool $failed = false;

            public function insert(
                string $category,
                string $type,
                string $level,
                string $description,
                ?string $contextJson,
                ?int $userId,
                ?string $ipAddress = null
            ): void {
                if (!$this->failed) {
                    $this->failed = true;
                    throw new \PDOException('event_log indisponible');
                }
                parent::insert($category, $type, $level, $description, $contextJson, $userId, $ipAddress);
            }
        };
        (new \ReflectionProperty(ConfigAccountController::class, 'journalService'))
            ->setValue($this->controller, new JournalService($failingOnce));

        try {
            $this->save($this->update($accountId, 'Compte unité', self::OTHER_IBAN, 'Unité Saint-Jean'));
            $this->fail('the journal failure reaches the caller');
        } catch (\PDOException) {
        }

        $this->assertFalse($this->pdo->inTransaction(), 'nothing left open');
        $this->assertSame(self::IBAN, $this->accountRepository->findById($accountId)?->iban, 'rolled back');
        $this->assertSame(0, $this->countEvents('account_payment_details_changed'));

        $retry = $this->save($this->update($accountId, 'Compte unité', self::OTHER_IBAN, 'Unité Saint-Jean'));

        $this->assertSame(200, $retry->getStatusCode());
        $this->assertSame(self::OTHER_IBAN, $this->accountRepository->findById($accountId)?->iban);
        $this->assertSame(1, $this->countEvents('account_payment_details_changed'));
        $this->assertCount(1, $this->attentionPoints());
    }

    private function accountWithIban(string $name): int
    {
        return $this->accountRepository->create(
            $name,
            Account::TYPE_BANK,
            null,
            self::IBAN,
            'Unité Saint-Jean',
            'intendant'
        );
    }

    /** @return list<\Core\Attention\AttentionPoint> */
    private function attentionPoints(): array
    {
        return array_values((new PaymentDetailsChangeAttentionProvider(new JournalRepository($this->pdo)))->collect(1));
    }

    /** @return array<string, mixed> */
    private function update(int $id, string $name, string $iban, string $holder): array
    {
        return [
            'action' => 'update',
            'id' => $id,
            'name' => $name,
            'account_type' => Account::TYPE_BANK,
            'iban' => $iban,
            'holder_name' => $holder,
            'role_min_view' => 'intendant',
        ];
    }

    private function countEvents(string $type): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $stmt->execute([$type]);

        return (int) $stmt->fetchColumn();
    }

    // ── harness ───────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $payload
     */
    private function save(array $payload): \Core\Http\Response
    {
        $payload['_csrf_token'] = CsrfGuard::generateToken();

        $request = new RequestWithInput('POST', '/config/finance/accounts', [], $payload, [], [], (string) json_encode($payload));

        return $this->controller->save($request, []);
    }

    private function createAccount(string $name, string $roleMinView): int
    {
        return $this->accountRepository->create($name, Account::TYPE_BANK, null, null, null, $roleMinView);
    }

    /**
     * A receipt file, stamped with the floor its account had at upload
     * time — which is what Service\ReceiptService does for real.
     */
    private function attachReceiptFile(int $accountId, string $roleMin): int
    {
        $fileId = $this->fileRepository->create(
            'finance/recu-stored.pdf',
            'recu.pdf',
            'application/pdf',
            1024,
            $roleMin,
            'finance',
            null
        );

        $this->pdo->prepare(
            'INSERT INTO finance_attachments (account_id, file_id, mime_type, original_filename, uploaded_at)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$accountId, $fileId, 'application/pdf', 'recu.pdf', '2026-09-01 10:00:00']);

        return $fileId;
    }

    private function campaignWorkbook(int $accountId, string $roleMin): int
    {
        $fileId = $this->fileRepository->create(
            'finance/campaigns/source-' . $accountId . '.xlsx.enc',
            'campagne.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            1024,
            $roleMin,
            'finance',
            null
        );
        $this->pdo->exec("INSERT OR IGNORE INTO scout_years (id, label, start_date, end_date) VALUES (1, '2026-2027', '2026-09-01', '2027-08-31')");
        $this->pdo->prepare(
            'INSERT INTO finance_campaigns (label, scout_year_id, account_id, source_file_id) VALUES (?, 1, ?, ?)'
        )->execute(['Cotisations', $accountId, $fileId]);

        return $fileId;
    }

    private function roleMinOf(int $fileId): string
    {
        $stmt = $this->pdo->prepare('SELECT role_min FROM files WHERE id = ?');
        $stmt->execute([$fileId]);

        return (string) $stmt->fetchColumn();
    }

    /**
     * @return array<int, string>
     */
    private function accountNames(): array
    {
        return array_map(
            static fn (Account $account): string => $account->name,
            $this->accountRepository->findAllOrdered()
        );
    }

    private function twig(): Environment
    {
        $twig = TestTwig::create(['finance']);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/config/finance/accounts');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        return $twig;
    }
}
