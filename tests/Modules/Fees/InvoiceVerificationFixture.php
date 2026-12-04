<?php

declare(strict_types=1);

namespace Tests\Modules\Fees;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\Import\FeeCategoryRepository;
use Core\Import\RosterSnapshotRepository;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Modules\Fees\FeeTariff;
use Modules\Fees\Invoice\InvoiceLine;
use Modules\Fees\Invoice\InvoicePerson;
use Modules\Fees\Invoice\ParsedInvoice;
use Modules\Fees\Repository\HouseholdDetailRepository;
use Modules\Fees\Repository\HouseholdTariffRepository;
use Modules\Fees\Repository\InvoiceRepository;
use Modules\Fees\Service\BrevetDetector;
use Modules\Fees\Service\HouseholdTariffService;
use Modules\Fees\Service\InvoiceVerificationService;
use Modules\Fees\Service\TariffConfigurationService;
use Modules\Fees\Value\StoredInvoice;
use Tests\DatabaseTestHelper;

/** Entirely synthetic data, including prices and identifiers; no uploaded document is used. */
final class InvoiceVerificationFixture
{
    public \PDO $pdo;
    public InvoiceRepository $invoices;
    public RosterSnapshotRepository $snapshots;
    public HouseholdTariffService $tariffs;
    public TariffConfigurationService $configuration;
    public ScoutYearService $years;
    public SectionService $sections;
    public HouseholdDetailRepository $names;
    public int $yearId;
    public int $previousYearId;
    public int $sectionId;
    public int $otherSectionId;
    public FeeCategoryRepository $categories;
    /** @var array<string, int> */
    public array $feeIds = [];
    private EncryptionService $encryption;
    private int $unknownFeeId;
    private int $functionId;
    private int $memberCounter = 0;
    private int $invoiceCounter = 0;
    /** @var array<string, int> */
    private array $matched = [];
    private string $startDate;
    private string $endingYear;

    public function __construct(public string $yearLabel = '2026-2027', ?string $confirmedYear = '2026-2027')
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FeesTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('e', 32), str_repeat('b', 32));
        $this->years = new ScoutYearService($this->pdo);
        $this->yearId = $this->years->ensureYear($yearLabel);
        $this->previousYearId = $this->years->ensureYear(ScoutYearService::previousLabel($yearLabel));
        $this->startDate = substr($yearLabel, 0, 4) . '-09-01';
        $this->endingYear = substr($yearLabel, 5, 4);
        $this->pdo->prepare(
            'INSERT INTO import_journal (scout_year_id, line_count, member_count, imported_at) VALUES (?, 0, 0, ?)'
        )->execute([$this->previousYearId, substr($yearLabel, 0, 4) . '-08-31 10:00:00']);
        $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, 1)')
            ->execute(['ZX777_BRANCH', 'Branche fictive']);
        $branchId = (int) $this->pdo->lastInsertId();
        foreach (['ZX777A1' => 'Section fictive Alpha', 'ZX777B1' => 'Section fictive Beta'] as $code => $name) {
            $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)')
                ->execute([$branchId, $code, $name]);
            if ($code === 'ZX777A1') {
                $this->sectionId = (int) $this->pdo->lastInsertId();
            } else {
                $this->otherSectionId = (int) $this->pdo->lastInsertId();
            }
        }
        $this->pdo->prepare('INSERT INTO functions (desk_code, label, role) VALUES (?, ?, ?)')
            ->execute(['ZX777_FUNCTION', 'Fonction fictive', 'identified']);
        $this->functionId = (int) $this->pdo->lastInsertId();
        $this->categories = new FeeCategoryRepository($this->pdo);
        foreach (FeeTariff::cases() as $tariff) {
            $this->feeIds[$tariff->value] = $this->categories->create('ZX777_' . $tariff->name, $tariff->label());
        }
        $this->unknownFeeId = $this->categories->create('ZX777_UNMAPPED', 'Formule fictive inconnue');
        $this->tariffs = new HouseholdTariffService(new HouseholdTariffRepository($this->pdo), $this->categories);
        foreach (['normal' => 4100, 'couple' => 3300, 'family' => 2900, 'iama' => 1900, 'guest' => 1100] as $key => $price) {
            $this->tariffs->save(FeeTariff::from($key), null, $price);
        }
        $this->configuration = FeesTestHelper::configuration(
            $this->pdo, $this->tariffs, $this->categories, $confirmedYear
        );
        $connection = Connection::withPdo($this->pdo);
        $this->sections = new SectionService(
            new SectionRepository($connection),
            new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
        );
        $this->names = new HouseholdDetailRepository($this->pdo, $this->encryption);
        $this->invoices = new InvoiceRepository($this->pdo);
        $this->snapshots = new RosterSnapshotRepository($this->pdo);
    }

    public function service(?BrevetDetector $detector = null): InvoiceVerificationService
    {
        return new InvoiceVerificationService(
            $this->invoices,
            $this->snapshots,
            $this->tariffs,
            $this->sections,
            $this->names,
            $this->configuration,
            $this->years,
            $detector
        );
    }

    /**
     * Null starts use the season's start. [null] stages an unknown function date;
     * an empty list stages a member with no function. Previous presence is inactive deliberately.
     *
     * @param list<?string>|null $starts
     * @return array{id: int, year_id: int, person: InvoicePerson}
     */
    public function member(
        FeeTariff|string|null $tariff = FeeTariff::NORMAL,
        ?array $starts = null,
        ?int $sectionId = 0,
        bool $previous = false,
        ?string $formation = null,
        bool $leaving = false
    ): array {
        $suffix = self::letters($this->memberCounter++);
        $first = 'Essai' . $suffix;
        $last = 'Fictif' . $suffix;
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute(['ZX777_PERSON_' . $suffix]);
        $memberId = (int) $this->pdo->lastInsertId();
        $feeId = $tariff instanceof FeeTariff ? $this->feeIds[$tariff->value]
            : ($tariff === null ? null : $this->unknownFeeId);
        $statement = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, '
            . 'birth_date_encrypted, fee_category_id, formation_level, leaving, is_active) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $identity = [
            $this->encryption->encrypt($first, 'member_years.first_name'),
            $this->encryption->encrypt($last, 'member_years.last_name'),
            $this->encryption->encrypt('2000-01-01', 'member_years.birth_date'),
        ];
        $statement->execute([$memberId, $this->yearId, ...$identity, $feeId, $formation, $leaving ? 1 : 0, 1]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        foreach ($starts ?? [$this->startDate] as $index => $start) {
            $this->pdo->prepare(
                'INSERT INTO member_functions (member_year_id, function_id, section_id, start_date, is_main_function) '
                . 'VALUES (?, ?, ?, ?, ?)'
            )->execute([$memberYearId, $this->functionId, $sectionId === 0 ? $this->sectionId : $sectionId, $start,
                $index === 0 ? 1 : 0]);
        }
        if ($previous) {
            $statement->execute([$memberId, $this->previousYearId, ...$identity, $feeId, $formation, 0, 0]);
        }
        $person = new InvoicePerson($last, $first, '2000-01-01', null);
        $this->matched[$person->matchKey()] = $memberId;

        return ['id' => $memberId, 'year_id' => $memberYearId, 'person' => $person];
    }

    public function snapshot(): int
    {
        return $this->snapshots->capture(
            $this->yearId,
            new \DateTimeImmutable($this->endingYear . '-08-31 12:00:00')
        )->id;
    }

    /** @param list<InvoiceLine> $lines */
    public function invoice(array $lines, ?int $snapshotId = 0): StoredInvoice
    {
        $id = $this->invoices->store(
            new ParsedInvoice(
                'TEST-' . str_pad((string) ++$this->invoiceCounter, 6, '0', STR_PAD_LEFT),
                $this->endingYear . '-08-31',
                $lines,
                array_sum(array_map(static fn(InvoiceLine $line): int => $line->amountCents, $lines)),
                null,
                null,
                null,
                0
            ),
            $this->yearId,
            $snapshotId === 0 ? $this->snapshot() : $snapshotId,
            null,
            ['ZX777A1' => $this->sectionId, 'ZX777B1' => $this->otherSectionId],
            $this->matched
        );

        return $this->invoices->findById($id) ?? throw new \LogicException('The synthetic invoice was not stored.');
    }

    /** @param list<array{id: int, year_id: int, person: InvoicePerson}> $members */
    public function line(
        string $reference,
        int $price,
        array $members = [],
        ?string $sectionCode = 'ZX777A1',
        ?int $quantity = null
    ): InvoiceLine {
        $quantity ??= count($members);

        return new InvoiceLine(
            $reference,
            $reference === 'RED_ANIM_BREV' ? 'Réduction animateur breveté' : 'Cotisation de test',
            $sectionCode,
            $price,
            $quantity,
            $price * $quantity,
            array_column($members, 'person')
        );
    }

    private static function letters(int $index): string
    {
        $value = '';
        do {
            $value = chr(65 + $index % 26) . $value;
            $index = intdiv($index, 26) - 1;
        } while ($index >= 0);

        return $value;
    }
}
