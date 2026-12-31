<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Service\AccountSectionNames;
use Modules\Finance\Service\FinanceAccountService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class FinanceAccountServiceTest extends TestCase
{
    private \PDO $pdo;
    private AccountRepository $accountRepository;
    private FinanceAccountService $service;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accountRepository = new AccountRepository($this->pdo, $encryption);
        $this->service = new FinanceAccountService($this->accountRepository);
    }

    /**
     * The categories another module's picker offers (issue #838): seeded
     * first, then only the active ones, as id and name.
     */
    public function testGetCategoriesSeedsThenListsTheActiveCategoriesAsIdAndName(): void
    {
        $categories = new CategoryRepository($this->pdo);
        $seeded = false;
        $service = new FinanceAccountService(
            $this->accountRepository,
            $categories,
            static function () use ($categories, &$seeded): void {
                $seeded = true;
                $categories->create('Cotisations', 'Cotisations annuelles');
                $archived = $categories->create('Ancienne', 'Plus utilisée');
                $categories->setActive($archived, false);
            }
        );

        $listed = $service->getCategories();

        $this->assertTrue($seeded, 'the defaults are seeded before the list is read');
        $this->assertCount(1, $listed);
        $this->assertSame(['id', 'name'], array_keys($listed[0]));
        $this->assertSame('Cotisations', $listed[0]['name']);
        $this->assertIsInt($listed[0]['id']);
    }

    public function testGetCategoriesIsEmptyWithoutACategoryRepository(): void
    {
        $this->assertSame([], $this->service->getCategories());
    }

    /**
     * Issue #2246 — another module's picker shows a section's account under
     * the name its section has now, and follows a rename, while the stored
     * name (a payment's beneficiary fallback) and the id stay what they are.
     */
    public function testGetConfiguredAccountsLabelsASectionsAccountWithItsCurrentName(): void
    {
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('BAL', 'Baladins', 10)");
        $branchId = (int) $this->pdo->lastInsertId();
        $section = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $section->execute(['SV025B1', $branchId, 'Dauphins']);
        $sectionId = (int) $this->pdo->lastInsertId();
        $section->execute(['SV025B2', $branchId, null]);
        $unnamedSectionId = (int) $this->pdo->lastInsertId();

        $sectionAccount = $this->activeAccount('SV025B1', $sectionId, true);
        $unnamed = $this->activeAccount('SV025B2', $unnamedSectionId, true);
        $byHand = $this->activeAccount('Caisse des Dauphins', $sectionId, true);
        $unit = $this->activeAccount("Staff d'U", null, false);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $service = new FinanceAccountService($this->accountRepository, null, null, new AccountSectionNames(
            new SectionService(
                new SectionRepository($connection),
                new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
            )
        ));

        $listed = array_column($service->getConfiguredAccounts(), null, 'id');

        $this->assertSame('Dauphins', $listed[$sectionAccount]['label']);
        $this->assertSame('SV025B1', $listed[$sectionAccount]['name']);
        $this->assertSame('SV025B2', $listed[$unnamed]['label']);
        $this->assertSame('Caisse des Dauphins', $listed[$byHand]['label']);
        $this->assertSame("Staff d'U", $listed[$unit]['label']);

        $this->pdo->prepare("UPDATE sections SET name = 'Pingouins' WHERE id = ?")->execute([$sectionId]);
        $renamed = array_column($service->getConfiguredAccounts(), null, 'id');

        $this->assertSame('Pingouins', $renamed[$sectionAccount]['label']);
        $this->assertSame('SV025B1', $renamed[$sectionAccount]['name']);
    }

    public function testGetConfiguredAccountsLabelIsTheStoredNameWithoutSectionNames(): void
    {
        $id = $this->activeAccount('SV025B1', 3, true);

        $listed = array_column($this->service->getConfiguredAccounts(), null, 'id');

        $this->assertSame('SV025B1', $listed[$id]['label']);
    }

    private function activeAccount(string $name, ?int $sectionId, bool $isDefault): int
    {
        $id = $this->accountRepository->create($name, 'bank', $sectionId, null, null, 'intendant', isDefault: $isDefault);
        $this->accountRepository->updateStatus($id, 'active');

        return $id;
    }

    public function testGetConfiguredAccountsReturnsOnlyActiveAccounts(): void
    {
        $activeId = $this->accountRepository->create('Compte actif', 'bank', null, 'BE68539007547034', 'Unité', 'intendant');
        $this->accountRepository->updateStatus($activeId, 'active');

        $draftId = $this->accountRepository->create('Compte brouillon', 'bank', null, null, null, 'intendant');

        $accounts = $this->service->getConfiguredAccounts();

        $ids = array_column($accounts, 'id');
        $this->assertContains($activeId, $ids);
        $this->assertNotContains($draftId, $ids);
    }

    public function testGetConfiguredAccountsExposesIbanAndSectionId(): void
    {
        $id = $this->accountRepository->create('Compte Louveteaux', 'bank', 3, 'BE68539007547034', 'Unité', 'intendant');
        $this->accountRepository->updateStatus($id, 'active');

        $accounts = $this->service->getConfiguredAccounts();
        $found = current(array_filter($accounts, fn($a) => $a['id'] === $id));

        $this->assertNotFalse($found);
        $this->assertSame('BE68539007547034', $found['iban']);
        $this->assertSame('Unité', $found['holder_name']);
        $this->assertSame(3, $found['section_id']);
    }

    public function testGetDefaultAccountForSectionReturnsTheSectionsAccount(): void
    {
        $id = $this->accountRepository->create('Compte Louveteaux', 'bank', 5, 'BE68539007547034', 'Unité', 'intendant');
        $this->accountRepository->updateStatus($id, 'active');

        $this->assertSame($id, $this->service->getDefaultAccountForSection(5));
    }

    public function testGetDefaultAccountForSectionReturnsNullWhenNoneConfigured(): void
    {
        $this->assertNull($this->service->getDefaultAccountForSection(999));
    }

    public function testGetDefaultAccountForSectionIgnoresInactiveAccounts(): void
    {
        $id = $this->accountRepository->create('Compte brouillon', 'bank', 7, null, null, 'intendant');
        // Left in 'draft' status — never activated.

        $this->assertNull($this->service->getDefaultAccountForSection(7));
        // Silence unused-variable static analysis concern about $id being intentionally unused beyond creation.
        $this->assertGreaterThan(0, $id);
    }
}
