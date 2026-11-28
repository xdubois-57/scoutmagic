<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member\Duplicate;

use Core\Journal\JournalService;

/**
 * A {@see MemberMergeListener} that only repoints columns (issue #1462):
 * what most modules need, written down as constants by the module's own
 * subclass — its tables, which core does not know, and their collision
 * rules.
 *
 * - UNIQUE: table => [member column, the rest of its unique index, which
 *   row stays — 'kept', or a column whose larger value wins]
 *   ({@see MergeRowRepository::repointUnique()});
 * - PLAIN: table => its member columns with no unique index — the row
 *   simply follows;
 * - PREVIEW: what the merge screen announces, in the module's own words:
 *   label => [table, column], or label => table => columns (PLAIN's own
 *   shape), every count summed.
 *
 * A UNIQUE collision deletes the losing row, so each is journalled
 * (`member_merge_collisions`, under the module's id): ids and the count per
 * table, never what the row held.
 *
 * Tests\Architecture\ModuleMemberReferencesFollowTheMergeTest holds every
 * module's member columns against these lists.
 */
abstract class RepointingMergeListener implements MemberMergeListener
{
    /** @var array<string, array{string, list<string>, string}> */
    protected const UNIQUE = [];

    /** @var array<string, list<string>> */
    protected const PLAIN = [];

    /** @var array<string, array{string, string}|array<string, list<string>>> */
    protected const PREVIEW = [];

    public function __construct(private MergeRowRepository $rows, private JournalService $journal)
    {
    }

    public function mergePreview(int $duplicateMemberId): array
    {
        $preview = [];
        foreach (static::PREVIEW as $label => $spec) {
            $columns = array_is_list($spec) ? [$spec[0] => [$spec[1]]] : $spec;
            $preview[$label] = 0;
            foreach ($columns as $table => $names) {
                foreach ($names as $column) {
                    $preview[$label] += $this->rows->count($table, $column, $duplicateMemberId);
                }
            }
        }

        return $preview;
    }

    public function onMembersMerged(int $keptMemberId, int $duplicateMemberId): int
    {
        $handled = 0;
        $collisions = [];
        foreach (static::UNIQUE as $table => [$column, $scope, $winner]) {
            $result = $this->rows->repointUnique(
                $table,
                $column,
                $scope,
                $winner,
                $keptMemberId,
                $duplicateMemberId
            );
            $handled += $result['handled'];
            if ($result['collisions'] > 0) {
                $collisions[$table] = $result['collisions'];
            }
        }
        foreach (static::PLAIN as $table => $columns) {
            foreach ($columns as $column) {
                $handled += $this->rows->repoint($table, $column, $keptMemberId, $duplicateMemberId);
            }
        }

        if ($collisions !== []) {
            $this->journal->log(
                $this->moduleId(),
                'member_merge_collisions',
                'info',
                'Fusion de fiches : données présentes sous les deux fiches, '
                    . 'une seule est gardée selon la règle de chaque donnée',
                [
                    'kept_member_id' => $keptMemberId,
                    'merged_member_id' => $duplicateMemberId,
                    'collisions' => $collisions,
                ]
            );
        }

        return $handled;
    }
}
