<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Service;

use Core\Journal\JournalService;
use Core\Member\Duplicate\MemberMergeListener;
use Modules\Presences\Repository\FamilyNoteRepository;
use Modules\Presences\Repository\PresenceRepository;

/**
 * Brings an animé's recorded evenings along when two of their identities
 * are merged (issue #1462). Without it the evenings pointed under the
 * absorbed identity came back « non renseigné » and the animé's rate fell
 * to zero.
 *
 * **Collision rule:** an evening recorded under both identities keeps the
 * row written last — the most recent decision about that evening — and the
 * other is deleted, since the sheet holds one decision per animé and
 * evening. Nothing goes unsaid: the number of such evenings is journalled
 * (`presences_merge_collisions`, ids and a count, never a name or a
 * comment). The same holds for what a family said (#1713): a meeting
 * noted under both identities is counted in `family_note_collisions`.
 */
final class PresenceMergeListener implements MemberMergeListener
{
    public function __construct(
        private PresenceRepository $presences,
        private JournalService $journal,
        private FamilyNoteRepository $familyNotes
    ) {
    }

    public function mergePreview(int $duplicateMemberId): array
    {
        $preview = ['soirée(s) de présence' => $this->presences->countForMember($duplicateMemberId)];
        $preview['absence(s) signalée(s) par la famille'] = $this->familyNotes->countForMember($duplicateMemberId);

        return $preview;
    }

    public function onMembersMerged(int $keptMemberId, int $duplicateMemberId): int
    {
        $result = $this->presences->mergeMember($keptMemberId, $duplicateMemberId);
        // What the family said comes along too (#1713): the excuse and the
        // word given last are kept, each with its author and date.
        $family = $this->familyNotes->mergeMember($keptMemberId, $duplicateMemberId);

        if ($result['collisions'] > 0 || $family['collisions'] > 0) {
            $this->journal->log(
                'presences',
                'presences_merge_collisions',
                'info',
                'Fusion de fiches : soirées pointées sous les deux fiches, la saisie la plus récente est gardée : '
                    . $result['collisions']
                    . ' ; absences signalées sous les deux fiches, la plus récente est gardée : '
                    . $family['collisions'],
                [
                    'kept_member_id' => $keptMemberId,
                    'merged_member_id' => $duplicateMemberId,
                    'collisions' => $result['collisions'],
                    'family_note_collisions' => $family['collisions'],
                ]
            );
        }

        return $result['handled'] + $family['handled'];
    }

    public function moduleId(): string
    {
        return 'presences';
    }
}
