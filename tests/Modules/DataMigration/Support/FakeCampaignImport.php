<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Support;

use Core\Service\TextNormalizerService;
use Modules\Finance\Api\CampaignImportInterface;
use Modules\Finance\Api\CarryingMovement;
use Modules\Finance\Api\CommunicationStanding;
use Modules\Finance\Api\ImportedCampaign;
use Modules\Finance\Api\ImportedCampaignRow;
use Modules\Finance\Api\ImposedCommunication;

/** The finance module's half of « Campagnes de paiement », in memory. */
final class FakeCampaignImport implements CampaignImportInterface
{
    /** @var list<ImportedCampaign> */
    public array $campaigns = [];

    /** @var list<array{0: int, 1: ImportedCampaignRow}> */
    public array $rows = [];

    /** @var array<string, true> twelve digits already given */
    public array $taken = [];

    /** @var array<string, list<string>> twelve digits => dates of the movements carrying them */
    public array $movements = [];

    /** @var array<string, true> names a disabled category bears */
    public array $disabled = [];

    /** @var array<int, int> campaign id here => account id */
    public array $accountsByCampaign = [];

    /** @var list<int> the accounts a communication was looked up on */
    public array $askedOn = [];

    public bool $historyComplete = true;

    /**
     * @param array<string, list<int>> $accountsByIban
     * @param array<string, int> $categories name => id
     */
    public function __construct(public array $accountsByIban, public array $categories)
    {
    }

    public function accountIdsForIban(string $iban): array
    {
        return $this->accountsByIban[str_replace(' ', '', $iban)] ?? [];
    }

    public function categoryIdByName(string $name): ?int
    {
        foreach ($this->categories as $known => $id) {
            if (TextNormalizerService::fold($known) === TextNormalizerService::fold($name)) {
                return $id;
            }
        }

        return null;
    }

    public function canCreateCategory(string $name): bool
    {
        return !isset($this->disabled[$name]) && $this->categoryIdByName($name) === null;
    }

    public function createCategory(string $name, ?int $actorUserAccountId): ?int
    {
        return $this->categories[$name] = 100 + count($this->categories);
    }

    public function communicationStanding(string $communication, int $accountId): CommunicationStanding
    {
        $this->askedOn[] = $accountId;
        $digits = (string) preg_replace('/\D+/', '', $communication);
        $valid = strlen($digits) === 12
            && ((int) substr($digits, 0, 10) % 97 ?: 97) === (int) substr($digits, 10);

        return new CommunicationStanding(new ImposedCommunication(
            match (true) {
                !$valid => ImposedCommunication::STATUS_INVALID,
                isset($this->taken[$digits]) => ImposedCommunication::STATUS_TAKEN,
                default => ImposedCommunication::STATUS_FREE,
            },
            $communication,
            array_map(
                static fn (string $date): CarryingMovement
                    => new CarryingMovement(1, $date, 4500, 'Unité', CarryingMovement::STATE_ATTACHABLE, 4500),
                $this->movements[$digits] ?? []
            ),
            $this->historyComplete
        ));
    }

    public function accountIdOf(int $campaignId): ?int
    {
        return $this->accountsByCampaign[$campaignId] ?? null;
    }

    public function createCampaign(ImportedCampaign $campaign): int
    {
        $this->campaigns[] = $campaign;

        return count($this->campaigns);
    }

    public function addRow(int $campaignId, ImportedCampaignRow $row): int
    {
        $this->rows[] = [$campaignId, $row];

        return count($this->rows);
    }
}
