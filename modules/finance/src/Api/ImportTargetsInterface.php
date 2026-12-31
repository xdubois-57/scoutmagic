<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * What a former site names and an import has to find here: an account by
 * its IBAN, a category by its name. Shared by the contracts the data
 * migration module writes through — {@see MovementNoteImportInterface} and
 * {@see CampaignImportInterface} —, never consumed on its own.
 *
 * Every account is in scope: the data migration module is the
 * superadministrator's alone (specifications.md §28.2).
 */
interface ImportTargetsInterface
{
    /** The longest name of a category, in characters. */
    public const MAX_CATEGORY_NAME = 100;

    /**
     * The ids of every account carrying this IBAN, whatever its status — an
     * archived account keeps the movements it had. Empty when none does.
     *
     * @return list<int>
     */
    public function accountIdsForIban(string $iban): array;

    /**
     * The active category of this name — case, accents, punctuation and
     * spacing do not count — or null when there is none, or more than one.
     */
    public function categoryIdByName(string $name): ?int;

    /**
     * True when no category, active or not, bears this name — folded as
     * categoryIdByName() folds it — so that createCategory() would create
     * one. False for a disabled category of this name, or several: the
     * caller then does without it.
     */
    public function canCreateCategory(string $name): bool;

    /**
     * Creates an active category of this name, journaled as the
     * configuration page journals one, and returns its id. The check and the
     * insert are one step: when an active category of this name exists —
     * another caller created it meanwhile — its id is returned and nothing
     * is created twice. Null when another category bears the name (a
     * disabled one, or several), or the name is empty or too long.
     *
     * @throws \RuntimeException when another creation holds the step too long
     */
    public function createCategory(string $name, ?int $actorUserAccountId): ?int;
}
