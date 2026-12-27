<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\CategoryRuleRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AccountTransferCategoryService;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\FinanceService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class FinanceServiceTest extends TestCase
{
    private \PDO $pdo;
    private FinanceService $service;
    private AccountRepository $accountRepository;
    private FiscalYearRepository $fiscalYearRepository;
    private CategoryRepository $categoryRepository;
    private CategoryRuleRepository $categoryRuleRepository;
    private TransactionRepository $transactionRepository;
    private BalanceCheckpointRepository $checkpointRepository;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
);

        $this->accountRepository = new AccountRepository($this->pdo, $encryption);
        $this->fiscalYearRepository = new FiscalYearRepository($this->pdo, new ScoutYearService($this->pdo));
        $this->categoryRepository = new CategoryRepository($this->pdo);
        $this->categoryRuleRepository = new CategoryRuleRepository($this->pdo);
        $this->transactionRepository = new TransactionRepository($this->pdo, $encryption);
        $this->checkpointRepository = new BalanceCheckpointRepository($this->pdo);
        $balanceService = new BalanceService($this->checkpointRepository, $this->transactionRepository);
        $settingService = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $accountTransferCategoryService = new AccountTransferCategoryService(
            $this->categoryRepository, $this->categoryRuleRepository, $this->transactionRepository
        );

        $this->service = new FinanceService(
            $this->accountRepository,
            $this->categoryRepository,
            $this->fiscalYearRepository,
            $sectionService,
            $this->transactionRepository,
            $balanceService,
            $settingService,
            $this->categoryRuleRepository,
            $accountTransferCategoryService,
            new \Modules\Finance\Service\AccountVisibility(
                // No badge assigned in these fixtures, so the treasurer
                // rule is off and the module behaves exactly as it did
                // before it existed — which is what these tests assert.
                \Modules\Finance\Service\TreasurerScope::systemCaller()
            )
        );
    }

    public function testCreateAccountRejectsRoleMinViewBelowIntendant(): void
    {
        $this->expectException(FinanceException::class);

        $this->service->createAccount('Compte', Account::TYPE_BANK, null, null, null, 'identified');
    }

    public function testCreateAccountRejectsInvalidAccountType(): void
    {
        $this->expectException(FinanceException::class);

        $this->service->createAccount('Compte', 'crypto', null, null, null, 'intendant');
    }

    public function testCreateAccountRejectsEmptyName(): void
    {
        $this->expectException(FinanceException::class);

        $this->service->createAccount('   ', Account::TYPE_BANK, null, null, null, 'intendant');
    }

    public function testCreateAccountAcceptsValidRoleMinViewValues(): void
    {
        foreach (['intendant', 'chief', 'admin'] as $roleMinView) {
            $account = $this->service->createAccount("Compte {$roleMinView}", Account::TYPE_BANK, null, null, null, $roleMinView);
            $this->assertSame($roleMinView, $account->roleMinView);
        }
    }

    public function testCreateAccountStaysDraftWithoutIbanOrHolderName(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, null, null, 'intendant');

        $this->assertSame(Account::STATUS_DRAFT, $this->accountRepository->findById($account->id)->status);
    }

    public function testCreateAccountStaysDraftWithHolderNameAloneWithoutIban(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, null, 'Titulaire', 'intendant');

        $this->assertSame(Account::STATUS_DRAFT, $this->accountRepository->findById($account->id)->status);
    }

    public function testCreateAccountActivatesAutomaticallyWithIbanAndHolderName(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'BE92001511757023', 'Titulaire', 'intendant');

        $this->assertSame(Account::STATUS_ACTIVE, $this->accountRepository->findById($account->id)->status);
    }

    public function testCreateCashAccountActivatesImmediatelyWithoutIban(): void
    {
        $account = $this->service->createAccount('Caisse', Account::TYPE_CASH, null, null, null, 'intendant');

        $this->assertSame(Account::STATUS_ACTIVE, $this->accountRepository->findById($account->id)->status);
    }

    public function testCreateAccountNormalizesIbanCaseAndSpaces(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'be71 0961 2345 6769', 'Titulaire', 'intendant');

        $this->assertSame('BE71096123456769', $account->iban);
    }

    public function testCreateAccountRejectsInvalidIban(): void
    {
        $this->expectException(FinanceException::class);
        $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'BE71096123456760', 'Titulaire', 'intendant');
    }

    public function testCreateCashAccountDiscardsIbanAndHolderNameEvenIfPosted(): void
    {
        $account = $this->service->createAccount('Caisse', Account::TYPE_CASH, null, 'BE71096123456769', 'Titulaire', 'intendant');

        $this->assertNull($account->iban);
        $this->assertNull($account->holderName);
    }

    /**
     * Regression: an IBAN could not be removed. The config form always
     * posts both bank fields, so clearing the IBAN sends an empty string,
     * which normalizeBankFields() turns into null — and the repository's
     * old "null means leave unchanged" contract then kept the previous
     * value, along with its blind index and the account's "Virement
     * <compte>" system category.
     */
    public function testClearingTheIbanOnABankAccountActuallyRemovesIt(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'BE92001511757023', 'Titulaire', 'intendant');
        $this->assertSame('BE92001511757023', $account->iban);

        $updated = $this->service->updateAccount($account->id, 'Compte', Account::TYPE_BANK, null, '', '', 'intendant');

        $this->assertNull($updated->iban);
        $this->assertNull($updated->holderName);
    }

    /**
     * The transfer category is derived from the account's IBAN, so it must
     * go when the IBAN does (AccountTransferCategoryService::sync() already
     * removes it for an account with no IBAN — it just never ran on this
     * path before, because the IBAN never actually changed).
     */
    public function testClearingTheIbanAlsoRemovesTheAccountTransferCategory(): void
    {
        $account = $this->service->createAccount('Louveteaux', Account::TYPE_BANK, null, 'BE92001511757023', 'Titulaire', 'intendant');
        $this->assertNotNull($this->categoryRepository->findByAccountId($account->id));

        $this->service->updateAccount($account->id, 'Louveteaux', Account::TYPE_BANK, null, '', '', 'intendant');

        $this->assertNull($this->categoryRepository->findByAccountId($account->id));
    }

    public function testUpdateAccountToCashDiscardsExistingIbanAndHolderName(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'BE71096123456769', 'Titulaire', 'intendant');

        $updated = $this->service->updateAccount($account->id, 'Caisse', Account::TYPE_CASH, null, 'BE71096123456769', 'Titulaire', 'intendant');

        $this->assertNull($updated->iban);
        $this->assertNull($updated->holderName);
    }

    public function testUpdateAccountActivatesAutomaticallyOnceIbanAndHolderAreAdded(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, null, null, 'intendant');
        $this->assertSame(Account::STATUS_DRAFT, $this->accountRepository->findById($account->id)->status);

        $this->service->updateAccount($account->id, 'Compte', Account::TYPE_BANK, null, 'BE92001511757023', 'Titulaire', 'intendant');

        $this->assertSame(Account::STATUS_ACTIVE, $this->accountRepository->findById($account->id)->status);
    }

    public function testUpdateAccountNeverDeactivatesAnAlreadyActiveOrInactiveAccount(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'BE92001511757023', 'Titulaire', 'intendant');
        $this->service->setAccountActive($account->id, false);

        $this->service->updateAccount($account->id, 'Compte', Account::TYPE_BANK, null, 'BE92001511757023', 'Titulaire', 'intendant');

        $this->assertSame(Account::STATUS_INACTIVE, $this->accountRepository->findById($account->id)->status);
    }

    public function testGetAccountsForUserExcludesDraftAndArchivedAndBelowFloor(): void
    {
        $draft = $this->service->createAccount('Brouillon', Account::TYPE_BANK, null, null, null, 'intendant');
        $active = $this->service->createAccount('Actif intendant', Account::TYPE_BANK, null, 'BE65001511757024', 'Titulaire', 'intendant');
        $adminOnly = $this->service->createAccount('Réservé admin', Account::TYPE_BANK, null, 'BE38001511757025', 'Titulaire', 'admin');

        $visibleToIntendant = $this->service->getAccountsForUser(Role::INTENDANT);
        $this->assertCount(1, $visibleToIntendant);
        $this->assertSame($active->id, $visibleToIntendant[0]->id);

        $visibleToAdmin = $this->service->getAccountsForUser(Role::ADMIN);
        $this->assertCount(2, $visibleToAdmin);
    }

    public function testCreateCategoryRejectsEmptyDescription(): void
    {
        $this->expectException(FinanceException::class);

        $this->service->createCategory('Alimentation', '   ');
    }

    public function testCreateCategoryPersistsDescription(): void
    {
        $category = $this->service->createCategory('Alimentation', 'Achats de nourriture pour les activités.');

        $this->assertSame('Achats de nourriture pour les activités.', $category->description);
    }

    public function testUpdateCategoryRejectsEmptyDescription(): void
    {
        $category = $this->service->createCategory('Alimentation', 'Description de test');

        $this->expectException(FinanceException::class);
        $this->service->updateCategory($category->id, 'Alimentation', '');
    }

    public function testUpdateCategoryPersistsNewDescription(): void
    {
        $category = $this->service->createCategory('Alimentation', 'Ancienne description');

        $this->service->updateCategory($category->id, 'Alimentation', 'Nouvelle description');

        $this->assertSame('Nouvelle description', $this->categoryRepository->findById($category->id)->description);
    }

    public function testDeleteCategoryRejectsWhenReferencedByTransaction(): void
    {
        $category = $this->service->createCategory('Alimentation', 'Description de test');

        $stmt = $this->pdo->prepare("INSERT INTO finance_accounts (name, account_type) VALUES ('Compte', 'bank')");
        $stmt->execute();
        $accountId = (int) $this->pdo->lastInsertId();
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $transactionId = $this->transactionRepository->create(
            $accountId, $fiscalYearId, null, '2026-10-01', 'x', -1.0, $category->id, null, Transaction::SOURCE_MANUAL, null
        );

        $this->expectException(FinanceException::class);
        try {
            $this->service->deleteCategory($category->id);
        } finally {
            $this->assertNotNull($this->categoryRepository->findById($category->id));
            $this->assertSame($category->id, $this->transactionRepository->findById($transactionId)->categoryId);
        }
    }

    /**
     * A receivable names its category, and the payments it receives take
     * it (issue #838): deleting it would quietly drop that link.
     */
    public function testDeleteCategoryRejectsWhenAReceivableNamesIt(): void
    {
        $category = $this->service->createCategory('Camps', 'Description de test');
        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type) VALUES ('Compte', 'bank')");
        $accountId = (int) $this->pdo->lastInsertId();
        (new \Modules\Finance\Repository\ExpectedReceivableRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        ))->create('news', 1, $accountId, 4500, '+++123/4567/89002+++', null, null, $category->id);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches('/créances/');
        try {
            $this->service->deleteCategory($category->id);
        } finally {
            $this->assertNotNull($this->categoryRepository->findById($category->id));
        }
    }

    public function testDeleteCategoryRemovesRulesTargetingIt(): void
    {
        $category = $this->service->createCategory('Alimentation', 'Description de test');
        $ruleId = $this->categoryRuleRepository->create($category->id, 0, 'delhaize', null, null);

        $this->service->deleteCategory($category->id);

        $this->assertNull($this->categoryRuleRepository->findById($ruleId));
    }

    public function testDeleteCategoryThrowsWhenUnknown(): void
    {
        $this->expectException(FinanceException::class);
        $this->service->deleteCategory(9999);
    }

    public function testEnsureDefaultAccountsForSectionsIsIdempotent(): void
    {
        $branchStmt = $this->pdo->prepare("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('BAL', 'Baladins', 10)");
        $branchStmt->execute();
        $branchId = (int) $this->pdo->lastInsertId();
        $sectionStmt = $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('BAL01', ?, 'Renards')");
        $sectionStmt->execute([$branchId]);

        $this->service->ensureDefaultAccountsForSections();
        $this->assertCount(1, $this->service->getAllAccountsForConfig());

        $this->service->ensureDefaultAccountsForSections();
        $this->assertCount(1, $this->service->getAllAccountsForConfig());
    }

    /**
     * Issue #2159 — a section's default account created while the section
     * had no name keeps its Desk code as stored name; what a page shows is
     * the section's name now, and follows a later rename. Explicitly named
     * accounts, a section without a name and a section that no longer
     * resolves keep the stored name, which itself never changes.
     */
    public function testADefaultAccountIsLabelledWithItsSectionsCurrentName(): void
    {
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('BAL', 'Baladins', 10)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('SV025B1', ?, NULL)")
            ->execute([$branchId]);
        $sectionId = (int) $this->pdo->lastInsertId();
        $this->service->ensureDefaultAccountsForSections();
        $this->pdo->prepare("UPDATE sections SET name = 'Dauphins' WHERE id = ?")->execute([$sectionId]);

        $custom = $this->accountRepository->create('Staff d\'U', Account::TYPE_BANK, null, null, null, 'intendant');
        $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('SV025B3', ?, '  ')")
            ->execute([$branchId]);
        $unnamed = $this->accountRepository->create('SV025B3', Account::TYPE_BANK, (int) $this->pdo->lastInsertId(), null, null, 'intendant', isDefault: true);
        $orphan = $this->accountRepository->create('SV025B9', Account::TYPE_BANK, 9999, null, null, 'intendant', isDefault: true);
        // Created by hand with the section: the next configuration page flags
        // it default too, and it keeps the name somebody chose for it.
        $cash = $this->accountRepository->create('Caisse des Dauphins', Account::TYPE_CASH, $sectionId, null, null, 'intendant');
        $this->service->ensureDefaultAccountsForSections();
        $this->assertTrue($this->accountRepository->findById($cash)?->isDefault, 'the backfill flags it');

        $labels = [];
        foreach ($this->service->getAllAccountsForConfig() as $account) {
            $labels[$account->id] = $account->label();
        }
        $default = array_search('Dauphins', $labels, true);
        $this->assertIsInt($default);
        $this->assertSame('SV025B1', $this->accountRepository->findById($default)->name, 'the stored name is not renamed');
        $this->assertSame("Staff d'U", $labels[$custom]);
        $this->assertSame('SV025B3', $labels[$unnamed]);
        $this->assertSame('SV025B9', $labels[$orphan]);
        $this->assertSame('Caisse des Dauphins', $labels[$cash]);

        $this->pdo->prepare("UPDATE sections SET name = 'Pingouins' WHERE id = ?")->execute([$sectionId]);
        $renamed = array_values(array_filter(
            $this->service->getAllAccountsForConfig(),
            static fn(Account $account): bool => $account->id === $default
        ));
        $this->assertSame('Pingouins', $renamed[0]->label());

        // Named after the section on the day it was created: it keeps that
        // name, the one the section had or not.
        $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('SV025B4', ?, 'Louveteaux')")
            ->execute([$branchId]);
        $named = (int) $this->pdo->lastInsertId();
        $this->service->ensureDefaultAccountsForSections();
        $this->pdo->prepare("UPDATE sections SET name = 'Loups' WHERE id = ?")->execute([$named]);
        foreach ($this->service->getAllAccountsForConfig() as $account) {
            if ($account->sectionId === $named) {
                $this->assertSame('Louveteaux', $account->label());
            }
        }
    }

    public function testEnsureDefaultCategoriesCreatesTheBaselineSet(): void
    {
        $this->service->ensureDefaultCategories();

        $names = array_map(fn($c) => $c->name, $this->service->getAllCategories());
        foreach (["Fête d'unité", 'Camp été', 'Weekend de section', 'Grande journée', 'Formations',
                  'Calendriers', 'Matériel', 'Locaux', 'Subsides', 'Cotisations', "Temps d'Unité (TU)"] as $expected) {
            $this->assertContains($expected, $names);
        }
        $this->assertCount(11, $names);
    }

    public function testEnsureDefaultCategoriesSeedsNonEmptyDescriptionsAndIsDefaultFlag(): void
    {
        $this->service->ensureDefaultCategories();

        foreach ($this->service->getAllCategories() as $category) {
            $this->assertNotSame('', $category->description, "Category '{$category->name}' has no description");
            $this->assertTrue($category->isDefault);
        }
    }

    public function testEnsureDefaultCategoriesBackfillsDescriptionForPreExistingDefaultCategory(): void
    {
        // Simulates an installation whose default categories were created
        // before description/is_default existed — inserted directly, the
        // way ensureDefaultCategories() itself used to before this schema
        // change (no description, no is_default flag set).
        $id = $this->categoryRepository->create('Camp été');
        $this->assertSame('', $this->categoryRepository->findById($id)->description);

        $this->service->ensureDefaultCategories();

        $category = $this->categoryRepository->findById($id);
        $this->assertNotSame('', $category->description);
        $this->assertTrue($category->isDefault);
    }

    public function testEnsureDefaultCategoriesNeverOverwritesAnAdminWrittenDescription(): void
    {
        $this->service->ensureDefaultCategories();
        $camp = current(array_filter($this->service->getAllCategories(), fn($c) => $c->name === 'Camp été'));
        $this->service->updateCategory($camp->id, 'Camp été', 'Ma propre description');

        $this->service->ensureDefaultCategories();

        $this->assertSame('Ma propre description', $this->categoryRepository->findById($camp->id)->description);
    }

    public function testEnsureDefaultCategoriesNeverResurrectsARenamedDefault(): void
    {
        $this->service->ensureDefaultCategories();
        $camp = $this->service->getAllCategories()[0];
        $this->service->updateCategory($camp->id, 'Renommée par un admin', 'Description de test');

        $this->service->ensureDefaultCategories();

        $names = array_map(fn($c) => $c->name, $this->service->getAllCategories());
        $this->assertCount(11, $names);
        $this->assertContains('Renommée par un admin', $names);
    }

    public function testEnsureDefaultCategoriesNeverSeedsOnceAnyCategoryExists(): void
    {
        $this->service->createCategory('Catégorie personnalisée', 'Description de test');

        $this->service->ensureDefaultCategories();

        $names = array_map(fn($c) => $c->name, $this->service->getAllCategories());
        $this->assertSame(['Catégorie personnalisée'], $names);
    }

    /**
     * Activating an account creates its « Virement <compte> » category on
     * its own. A site whose first step was that must still get the
     * defaults — every receivable now names one of them (issue #838).
     */
    public function testEnsureDefaultCategoriesStillSeedsWhenOnlyATransferCategoryExists(): void
    {
        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type, status) VALUES ('Compte Unité', 'bank', 'active')");
        $this->categoryRepository->create('Virement Compte Unité', 'Transferts', (int) $this->pdo->lastInsertId());

        $this->service->ensureDefaultCategories();

        $names = array_map(fn($c) => $c->name, $this->service->getAllCategories());
        $this->assertContains('Cotisations', $names);
        $this->assertContains('Virement Compte Unité', $names);
        $this->assertCount(12, $names);
    }

    public function testEnsureDefaultCategoriesNeverResurrectsAFullyEmptiedList(): void
    {
        // Regression test: deleting every category (default or custom) —
        // the whole point of being able to delete a default category at
        // all — must never be mistaken for "never seeded" and have the
        // entire default set silently recreated on the next page load.
        $this->service->ensureDefaultCategories();
        foreach ($this->service->getAllCategories() as $category) {
            $this->service->deleteCategory($category->id);
        }
        $this->assertSame([], $this->service->getAllCategories());

        $this->service->ensureDefaultCategories();

        $this->assertSame([], $this->service->getAllCategories());
    }

    public function testEnsureDefaultCategoriesSeedsDefaultRulesAlongsideCategories(): void
    {
        $this->service->ensureDefaultCategories();

        $this->assertNotEmpty($this->categoryRuleRepository->findAllOrderedByPriority());
    }

    // --- resetDefaultCategoryRules() ---

    public function testResetDefaultCategoryRulesRecreatesDeletedDefaultRules(): void
    {
        $this->service->ensureDefaultCategories();
        $before = count($this->categoryRuleRepository->findAllOrderedByPriority());
        $this->assertGreaterThan(0, $before);

        foreach ($this->categoryRuleRepository->findAllOrderedByPriority() as $rule) {
            $this->categoryRuleRepository->delete($rule->id);
        }
        $this->assertSame([], $this->categoryRuleRepository->findAllOrderedByPriority());

        $this->service->resetDefaultCategoryRules();

        $this->assertCount($before, $this->categoryRuleRepository->findAllOrderedByPriority());
    }

    public function testResetDefaultCategoryRulesNeverTouchesCustomRules(): void
    {
        $this->service->ensureDefaultCategories();
        $custom = $this->service->createCategory('Ma catégorie perso', 'Description de test');
        $customRuleId = $this->categoryRuleRepository->create($custom->id, 999, 'mon-mot-cle', null, null);

        $this->service->resetDefaultCategoryRules();

        $rule = $this->categoryRuleRepository->findById($customRuleId);
        $this->assertNotNull($rule);
        $this->assertSame('mon-mot-cle', $rule->keywordPattern);
    }

    public function testResetDefaultCategoryRulesNeverTouchesSystemRules(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'BE71096123456769', 'Titulaire', 'intendant');
        $systemRule = $this->categoryRuleRepository->findSystemRuleForCategory(
            $this->categoryRepository->findByAccountId($account->id)->id
        );
        $this->assertNotNull($systemRule);

        $this->service->resetDefaultCategoryRules();

        $this->assertNotNull($this->categoryRuleRepository->findById($systemRule->id));
    }

    public function testResetDefaultCategoryRulesMovesDefaultRulesAboveCustomOnes(): void
    {
        $this->service->ensureDefaultCategories();
        $custom = $this->service->createCategory('Ma catégorie perso', 'Description de test');
        // Placed ahead of every default rule at creation time.
        $customRuleId = $this->categoryRuleRepository->create($custom->id, -1, 'mon-mot-cle', null, null);

        $this->service->resetDefaultCategoryRules();

        $ordered = $this->categoryRuleRepository->findAllOrderedByPriority();
        $customIndex = null;
        $firstDefaultIndex = null;
        foreach ($ordered as $index => $rule) {
            if ($rule->id === $customRuleId) {
                $customIndex = $index;
            }
            if ($rule->isDefault && $firstDefaultIndex === null) {
                $firstDefaultIndex = $index;
            }
        }
        $this->assertNotNull($customIndex);
        $this->assertNotNull($firstDefaultIndex);
        $this->assertLessThan($customIndex, $firstDefaultIndex);
    }

    public function testResetDefaultCategoryRulesKeepsSystemRulesAheadOfDefaultOnes(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'BE71096123456769', 'Titulaire', 'intendant');
        $this->service->ensureDefaultCategories();

        $this->service->resetDefaultCategoryRules();

        $ordered = $this->categoryRuleRepository->findAllOrderedByPriority();
        $this->assertTrue($ordered[0]->isSystem);
    }

    // --- ensureAccountTransferRules() ---

    public function testEnsureAccountTransferRulesCreatesMissingSystemRuleForAnEligibleAccount(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, 'BE71096123456769', 'Titulaire', 'intendant');
        $category = $this->categoryRepository->findByAccountId($account->id);
        $this->assertNotNull($category);
        // Simulates drift: the category/rule existed once but were lost
        // some other way (or never existed for an account that predates
        // this bookkeeping) — deleting them directly bypasses sync().
        $this->categoryRuleRepository->deleteAllForCategory($category->id);
        $this->categoryRepository->delete($category->id);
        $this->assertNull($this->categoryRepository->findByAccountId($account->id));

        $this->service->ensureAccountTransferRules();

        $recreated = $this->categoryRepository->findByAccountId($account->id);
        $this->assertNotNull($recreated);
        $this->assertNotNull($this->categoryRuleRepository->findSystemRuleForCategory($recreated->id));
    }

    public function testEnsureAccountTransferRulesIsANoOpForAnIneligibleAccount(): void
    {
        $this->service->createAccount('Compte', Account::TYPE_BANK, null, null, null, 'intendant');

        $this->service->ensureAccountTransferRules();

        $this->assertCount(0, $this->categoryRuleRepository->findAllOrderedByPriority());
    }

    // --- default account flag backfill ---

    public function testEnsureDefaultAccountsForSectionsBackfillsIsDefaultForPreExistingSectionAccount(): void
    {
        $branchStmt = $this->pdo->prepare("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchStmt->execute();
        $branchId = (int) $this->pdo->lastInsertId();
        $sectionStmt = $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', ?, 'Louveteaux')");
        $sectionStmt->execute([$branchId]);
        $sectionId = (int) $this->pdo->lastInsertId();

        // Simulates an account created before is_default existed: tied to
        // a section, but not flagged (bypasses ensureDefaultAccountsForSections()).
        $accountId = $this->accountRepository->create('Louveteaux', Account::TYPE_BANK, $sectionId, null, null, 'intendant');
        $this->assertFalse($this->accountRepository->findById($accountId)->isDefault);

        $this->service->ensureDefaultAccountsForSections();

        $this->assertTrue($this->accountRepository->findById($accountId)->isDefault);
    }

    // --- resetDefaultCategories() ---

    public function testResetDefaultCategoriesRecreatesADeletedOne(): void
    {
        $this->service->ensureDefaultCategories();
        $camp = current(array_filter($this->service->getAllCategories(), fn($c) => $c->name === 'Camp été'));
        $this->service->deleteCategory($camp->id);
        $this->assertCount(10, $this->service->getAllCategories());

        $this->service->resetDefaultCategories();

        $names = array_map(fn($c) => $c->name, $this->service->getAllCategories());
        $this->assertCount(11, $names);
        $this->assertContains('Camp été', $names);
    }

    public function testResetDefaultCategoriesNeverDuplicatesExistingOnes(): void
    {
        $this->service->ensureDefaultCategories();

        $this->service->resetDefaultCategories();

        $this->assertCount(11, $this->service->getAllCategories());
    }

    public function testResetDefaultCategoriesNeverTouchesCustomCategories(): void
    {
        $custom = $this->service->createCategory('Ma catégorie perso', 'Description de test');

        $this->service->resetDefaultCategories();

        $this->assertNotNull($this->categoryRepository->findById($custom->id));
    }

    public function testResetDefaultCategoriesSeedsRulesOnlyForRecreatedCategory(): void
    {
        $this->service->ensureDefaultCategories();
        $countBefore = count($this->categoryRuleRepository->findAllOrderedByPriority());

        $camp = current(array_filter($this->service->getAllCategories(), fn($c) => $c->name === 'Camp été'));
        $this->service->deleteCategory($camp->id);
        $countAfterDelete = count($this->categoryRuleRepository->findAllOrderedByPriority());
        $this->assertLessThan($countBefore, $countAfterDelete);

        $this->service->resetDefaultCategories();

        $this->assertSame($countBefore, count($this->categoryRuleRepository->findAllOrderedByPriority()));
    }

    // --- account transfer category/rule automation ---

    public function testCreateAccountCreatesTransferCategoryAndRuleWhenActivatedImmediately(): void
    {
        $account = $this->service->createAccount('Louveteaux', Account::TYPE_BANK, null, 'BE71096123456769', 'Titulaire', 'intendant');

        $category = $this->categoryRepository->findByAccountId($account->id);
        $this->assertNotNull($category);
        $this->assertSame('Virement Louveteaux', $category->name);

        $rule = $this->categoryRuleRepository->findSystemRuleForCategory($category->id);
        $this->assertNotNull($rule);
        $this->assertSame('BE71096123456769', $rule->counterpartyAccountPattern);
        $this->assertTrue($rule->isSystem);
    }

    public function testCreateDraftAccountCreatesNoTransferCategoryYet(): void
    {
        $account = $this->service->createAccount('Louveteaux', Account::TYPE_BANK, null, null, null, 'intendant');

        $this->assertSame(Account::STATUS_DRAFT, $account->status);
        $this->assertNull($this->categoryRepository->findByAccountId($account->id));
    }

    public function testUpdateAccountIbanUpdatesTheSystemRulePattern(): void
    {
        $account = $this->service->createAccount('Louveteaux', Account::TYPE_BANK, null, 'BE71096123456769', 'Titulaire', 'intendant');
        $category = $this->categoryRepository->findByAccountId($account->id);

        $this->service->updateAccount($account->id, 'Louveteaux', Account::TYPE_BANK, null, 'BE43001234567892', 'Titulaire', 'intendant');

        $rule = $this->categoryRuleRepository->findSystemRuleForCategory($category->id);
        $this->assertSame('BE43001234567892', $rule->counterpartyAccountPattern);
    }

    public function testDeactivateAccountRemovesTransferCategoryAndRule(): void
    {
        $account = $this->service->createAccount('Louveteaux', Account::TYPE_BANK, null, 'BE71096123456769', 'Titulaire', 'intendant');
        $categoryId = $this->categoryRepository->findByAccountId($account->id)->id;

        $this->service->setAccountActive($account->id, false);

        $this->assertNull($this->categoryRepository->findByAccountId($account->id));
        $this->assertNull($this->categoryRepository->findById($categoryId));
    }

    public function testReactivateAccountRecreatesTransferCategoryAndRule(): void
    {
        $account = $this->service->createAccount('Louveteaux', Account::TYPE_BANK, null, 'BE71096123456769', 'Titulaire', 'intendant');
        $this->service->setAccountActive($account->id, false);

        $this->service->setAccountActive($account->id, true);

        $category = $this->categoryRepository->findByAccountId($account->id);
        $this->assertNotNull($category);
        $rule = $this->categoryRuleRepository->findSystemRuleForCategory($category->id);
        $this->assertNotNull($rule);
    }

    public function testSetAccountActiveRejectsActivatingAStillDraftAccount(): void
    {
        $account = $this->service->createAccount('Compte', Account::TYPE_BANK, null, null, null, 'intendant');

        $this->expectException(FinanceException::class);
        $this->service->setAccountActive($account->id, true);
    }

    public function testUpdateAccountNeverChangesNameTypeOrSectionOfADefaultAccount(): void
    {
        $branchStmt = $this->pdo->prepare("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchStmt->execute();
        $branchId = (int) $this->pdo->lastInsertId();
        $sectionStmt = $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', ?, 'Louveteaux')");
        $sectionStmt->execute([$branchId]);
        $sectionId = (int) $this->pdo->lastInsertId();

        $this->service->ensureDefaultAccountsForSections();
        $account = current(array_filter($this->service->getAllAccountsForConfig(), fn($a) => $a->sectionId === $sectionId));
        $this->assertTrue($account->isDefault);

        $updated = $this->service->updateAccount($account->id, 'Nom modifié', Account::TYPE_CASH, null, null, null, 'admin');

        $this->assertSame($account->name, $updated->name);
        $this->assertSame(Account::TYPE_BANK, $updated->accountType);
        $this->assertSame($sectionId, $updated->sectionId);
        $this->assertSame('admin', $updated->roleMinView);
    }

    // --- getCategorySummary() ---

    public function testGetCategorySummaryReturnsEmptyArrayWhenNoMovements(): void
    {
        [$accountId, $fiscalYearId] = $this->createAccountAndFiscalYear();

        $this->assertSame([], $this->service->getCategorySummary($accountId, $fiscalYearId));
    }

    public function testGetCategorySummaryAggregatesIncomeAndExpensePerCategory(): void
    {
        [$accountId, $fiscalYearId] = $this->createAccountAndFiscalYear();
        $alimentation = $this->service->createCategory('Alimentation', 'Description de test');
        $this->createMovement($accountId, $fiscalYearId, -20.0, $alimentation->id);
        $this->createMovement($accountId, $fiscalYearId, -30.0, $alimentation->id);
        $this->createMovement($accountId, $fiscalYearId, 100.0, $alimentation->id);

        $summary = $this->service->getCategorySummary($accountId, $fiscalYearId);

        $this->assertCount(1, $summary);
        $this->assertSame($alimentation->id, $summary[0]['category_id']);
        $this->assertSame(100.0, $summary[0]['income']);
        $this->assertSame(50.0, $summary[0]['expense']);
        $this->assertSame(50.0, $summary[0]['total']);
    }

    public function testGetCategorySummaryGroupsUncategorizedMovements(): void
    {
        [$accountId, $fiscalYearId] = $this->createAccountAndFiscalYear();
        $this->createMovement($accountId, $fiscalYearId, -15.0, null);

        $summary = $this->service->getCategorySummary($accountId, $fiscalYearId);

        $this->assertCount(1, $summary);
        $this->assertNull($summary[0]['category_id']);
        $this->assertNull($summary[0]['category_name']);
    }

    public function testGetCategorySummarySortedByNetBalanceDescending(): void
    {
        [$accountId, $fiscalYearId] = $this->createAccountAndFiscalYear();
        // Name => movements. « Gros volume » takes in the most and still
        // ends up last: the order is the net balance's, not the income's.
        $movements = [
            'Gros volume' => [900.0, -1200.0],
            'Petit déficit' => [-2.0],
            'Équilibre B' => [40.0, -40.0],
            'Équilibre A' => [10.0, -10.0],
            'Camp' => [500.0],
            'Cotisations' => [100.0],
            'Moyen déficit' => [-50.0],
        ];
        foreach ($movements as $name => $amounts) {
            $category = $this->service->createCategory($name, 'Description de test');
            foreach ($amounts as $amount) {
                $this->createMovement($accountId, $fiscalYearId, $amount, $category->id);
            }
        }
        // Uncategorised is sorted like any other line.
        $this->createMovement($accountId, $fiscalYearId, 60.0, null);

        $summary = $this->service->getCategorySummary($accountId, $fiscalYearId);

        $this->assertSame(
            [500.0, 100.0, 60.0, 0.0, 0.0, -2.0, -50.0, -300.0],
            array_column($summary, 'total')
        );
        $this->assertSame(
            ['Camp', 'Cotisations', null, 'Équilibre A', 'Équilibre B', 'Petit déficit', 'Moyen déficit', 'Gros volume'],
            array_column($summary, 'category_name')
        );
    }

    public function testGetCategorySummaryScopedToAccountAndFiscalYear(): void
    {
        [$accountId, $fiscalYearId] = $this->createAccountAndFiscalYear();
        $otherAccountId = $this->accountRepository->create('Autre compte', Account::TYPE_BANK, null, null, null, 'intendant');
        $this->createMovement($accountId, $fiscalYearId, -20.0, null);
        $this->createMovement($otherAccountId, $fiscalYearId, -999.0, null);

        $summary = $this->service->getCategorySummary($accountId, $fiscalYearId);

        $this->assertSame(20.0, $summary[0]['expense']);
    }

    // --- getBalanceEvolution() ---

    public function testGetBalanceEvolutionEmptyWhenAccountOrFiscalYearUnknown(): void
    {
        $this->assertSame([], $this->service->getBalanceEvolution(9999, 9999));
    }

    public function testGetBalanceEvolutionOneEntryPerMonthForAPastFiscalYear(): void
    {
        // Entirely in the past, so "today" never truncates it — a
        // deterministic 12-entry result regardless of when the test runs.
        [$accountId, $fiscalYearId] = $this->createAccountAndFiscalYear('2020-01-01', '2020-12-31');
        $this->checkpointRepository->create($accountId, '2020-01-01', 1000.0, 'manual');

        $evolution = $this->service->getBalanceEvolution($accountId, $fiscalYearId);

        $this->assertCount(12, $evolution);
        $this->assertSame('2020-01', $evolution[0]['month']);
        $this->assertSame('2020-12', $evolution[11]['month']);
    }

    public function testGetBalanceEvolutionNeverProjectsPastToday(): void
    {
        $today = new \DateTimeImmutable('today');
        [$accountId, $fiscalYearId] = $this->createAccountAndFiscalYear($today->format('Y-m-d'), $today->modify('+1 year')->format('Y-m-d'));
        $this->checkpointRepository->create($accountId, $today->format('Y-m-d'), 1000.0, 'manual');

        $evolution = $this->service->getBalanceEvolution($accountId, $fiscalYearId);

        $lastMonth = end($evolution)['month'];
        $this->assertSame($today->format('Y-m'), $lastMonth);
    }

    public function testGetBalanceEvolutionReflectsCumulativeMovements(): void
    {
        [$accountId, $fiscalYearId] = $this->createAccountAndFiscalYear('2020-01-01', '2020-03-31');
        $this->checkpointRepository->create($accountId, '2020-01-01', 100.0, 'manual');
        $this->createMovementOnDate($accountId, $fiscalYearId, '2020-02-15', -20.0);

        $evolution = $this->service->getBalanceEvolution($accountId, $fiscalYearId);

        $balancesByMonth = [];
        foreach ($evolution as $point) {
            $balancesByMonth[$point['month']] = $point['balance'];
        }

        $this->assertSame(100.0, $balancesByMonth['2020-01']);
        $this->assertSame(80.0, $balancesByMonth['2020-02']);
        $this->assertSame(80.0, $balancesByMonth['2020-03']);
    }

    // --- buildNetCategoryBreakdown() ---

    public function testBuildNetCategoryBreakdownSplitsPositiveAndNegative(): void
    {
        $summary = [
            ['category_id' => 1, 'category_name' => 'Cotisations', 'income' => 200.0, 'expense' => 0.0, 'total' => 200.0],
            ['category_id' => 2, 'category_name' => 'Matériel', 'income' => 0.0, 'expense' => 50.0, 'total' => -50.0],
        ];

        $breakdown = $this->service->buildNetCategoryBreakdown($summary);

        $this->assertSame([['label' => 'Cotisations', 'net' => 200.0]], $breakdown['positive']);
        $this->assertSame([['label' => 'Matériel', 'net' => -50.0]], $breakdown['negative']);
    }

    /** Issue #2092 reorders the summary by net; the pie still names the larger incomes on a tie. */
    public function testBuildNetCategoryBreakdownSettlesEqualNetsByIncome(): void
    {
        $summary = [];
        // Alphabetical, as getCategorySummary() now hands equal nets over.
        foreach (['Alpha' => 100.0, 'Whiskey' => 200.0, 'Xray' => 300.0, 'Yankee' => 400.0, 'Zulu' => 500.0] as $name => $in) {
            $summary[] = ['category_id' => null, 'category_name' => $name, 'income' => $in,
                'expense' => $in - 100.0, 'total' => 100.0];
            $summary[] = ['category_id' => null, 'category_name' => $name . ' -', 'income' => $in,
                'expense' => $in + 100.0, 'total' => -100.0];
        }

        $breakdown = $this->service->buildNetCategoryBreakdown($summary);

        $this->assertSame(
            ['Zulu', 'Yankee', 'Xray', 'Whiskey', 'Autres (+)'],
            array_column($breakdown['positive'], 'label')
        );
        $this->assertSame(
            ['Zulu -', 'Yankee -', 'Xray -', 'Whiskey -', 'Autres (-)'],
            array_column($breakdown['negative'], 'label')
        );
    }

    public function testBuildNetCategoryBreakdownExcludesZeroNetCategories(): void
    {
        $summary = [
            ['category_id' => 1, 'category_name' => 'Équilibrée', 'income' => 50.0, 'expense' => 50.0, 'total' => 0.0],
        ];

        $breakdown = $this->service->buildNetCategoryBreakdown($summary);

        $this->assertSame([], $breakdown['positive']);
        $this->assertSame([], $breakdown['negative']);
    }

    public function testBuildNetCategoryBreakdownLabelsUncategorizedRow(): void
    {
        $summary = [
            ['category_id' => null, 'category_name' => null, 'income' => 10.0, 'expense' => 0.0, 'total' => 10.0],
        ];

        $breakdown = $this->service->buildNetCategoryBreakdown($summary);

        $this->assertSame('Non catégorisé', $breakdown['positive'][0]['label']);
    }

    public function testBuildNetCategoryBreakdownCapsAtFourWithAnOthersBucketPerSide(): void
    {
        $summary = [];
        foreach (range(1, 6) as $i) {
            $summary[] = ['category_id' => $i, 'category_name' => "Recette {$i}", 'income' => $i * 10.0, 'expense' => 0.0, 'total' => $i * 10.0];
        }
        foreach (range(7, 12) as $i) {
            $summary[] = ['category_id' => $i, 'category_name' => "Dépense {$i}", 'income' => 0.0, 'expense' => $i * 10.0, 'total' => -$i * 10.0];
        }

        $breakdown = $this->service->buildNetCategoryBreakdown($summary);

        $this->assertCount(5, $breakdown['positive']);
        $this->assertSame('Recette 6', $breakdown['positive'][0]['label']);
        $this->assertSame('Autres (+)', $breakdown['positive'][4]['label']);
        // Others = the two lowest positives (10 + 20 = 30).
        $this->assertSame(30.0, $breakdown['positive'][4]['net']);

        $this->assertCount(5, $breakdown['negative']);
        $this->assertSame('Dépense 12', $breakdown['negative'][0]['label']);
        $this->assertSame('Autres (-)', $breakdown['negative'][4]['label']);
        // Others = the two least-negative expenses (-70 + -80 = -150).
        $this->assertSame(-150.0, $breakdown['negative'][4]['net']);
    }

    public function testBuildNetCategoryBreakdownDoesNotAddOthersBucketAtOrBelowFour(): void
    {
        $summary = [];
        foreach (range(1, 4) as $i) {
            $summary[] = ['category_id' => $i, 'category_name' => "Recette {$i}", 'income' => $i * 10.0, 'expense' => 0.0, 'total' => $i * 10.0];
        }

        $breakdown = $this->service->buildNetCategoryBreakdown($summary);

        $this->assertCount(4, $breakdown['positive']);
        $this->assertSame([], $breakdown['negative']);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function createAccountAndFiscalYear(string $start = '2026-09-01', string $end = '2027-08-31'): array
    {
        $accountId = $this->accountRepository->create('Compte', Account::TYPE_BANK, null, null, null, 'intendant');
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, $start . ' - ' . $end, $start, $end);
        return [$accountId, $fiscalYearId];
    }

    private function createMovement(int $accountId, int $fiscalYearId, float $amount, ?int $categoryId): void
    {
        $this->transactionRepository->create(
            $accountId, $fiscalYearId, 'ref-' . uniqid(), '2026-10-01', 'x', $amount, $categoryId, null, Transaction::SOURCE_MANUAL, null
        );
    }

    private function createMovementOnDate(int $accountId, int $fiscalYearId, string $date, float $amount): void
    {
        $this->transactionRepository->create(
            $accountId, $fiscalYearId, 'ref-' . uniqid(), $date, 'x', $amount, null, null, Transaction::SOURCE_MANUAL, null
        );
    }
}
