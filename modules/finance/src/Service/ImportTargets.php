<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Service\TextNormalizerService;
use Modules\Finance\Api\ImportTargetsInterface;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\CategoryRepository;

/** The accounts and categories a migration names: see Api\ImportTargetsInterface. */
abstract class ImportTargets implements ImportTargetsInterface
{
    /** The width of `finance_categories.name`. */
    private const MAX_CATEGORY_NAME = 100;

    public function __construct(
        protected AccountRepository $accounts,
        protected CategoryRepository $categories,
        private EncryptionService $encryption,
        protected ?JournalService $journal = null
    ) {
    }

    public function accountIdsForIban(string $iban): array
    {
        $normalized = IbanNormalizer::normalize($iban);
        if ($normalized === '') {
            return [];
        }

        $blindIndex = $this->encryption->blindIndex($normalized, 'finance_iban');
        $ids = [];
        foreach ($this->accounts->findAllByIbanBlindIndex($blindIndex) as $account) {
            $ids[] = $account->id;
        }

        return $ids;
    }

    public function categoryIdByName(string $name): ?int
    {
        $wanted = TextNormalizerService::fold($name);
        if ($wanted === '') {
            return null;
        }

        $found = [];
        foreach ($this->categories->findActiveOrdered() as $category) {
            if (TextNormalizerService::fold($category->name) === $wanted) {
                $found[] = $category->id;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    public function canCreateCategory(string $name): bool
    {
        $wanted = TextNormalizerService::fold($name);
        if ($wanted === '') {
            return false;
        }
        foreach ($this->categories->findAllOrdered() as $category) {
            if (TextNormalizerService::fold($category->name) === $wanted) {
                return false;
            }
        }

        return true;
    }

    public function createCategory(string $name, ?int $actorUserAccountId): ?int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_CATEGORY_NAME) {
            return null;
        }

        return $this->categories->whileCreatingAlone(function () use ($name, $actorUserAccountId): ?int {
            // Another import may have created it while this one waited: the
            // line then takes that category rather than none.
            $existing = $this->categoryIdByName($name);
            if ($existing !== null) {
                return $existing;
            }
            if (!$this->canCreateCategory($name)) {
                return null;
            }

            return $this->insertCategory($name, $actorUserAccountId);
        });
    }

    private function insertCategory(string $name, ?int $actorUserAccountId): int
    {
        // The description is what the AI categorisation reads to tell
        // categories apart (FinanceService::createCategory()): the name says
        // the most a migration knows.
        $id = $this->categories->create($name, $name . ' (reprise de l\'ancien site)');
        $this->journal?->log(
            'finance',
            'category_created',
            'info',
            "Catégorie « {$name} » créée par la migration de données",
            ['category_id' => $id, 'origin' => 'data_migration'],
            $actorUserAccountId
        );

        return $id;
    }
}
