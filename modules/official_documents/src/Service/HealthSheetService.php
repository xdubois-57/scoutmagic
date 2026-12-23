<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\OfficialDocuments\Service;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Modules\OfficialDocuments\Repository\HealthSheetRepository;
use Modules\OfficialDocuments\Task\PurgeHealthSheetsHandler;
use Modules\OfficialDocuments\Value\HealthSheet;

/**
 * What happens to a health sheet, as opposed to how it is stored.
 *
 * Thin on purpose: the Repository owns the cipher and the JSON, the
 * controller owns the screen, and what is left here is the one thing
 * neither of them should decide — **what is allowed to be written down
 * about this.**
 *
 * The rule, from the chantier and not negotiable: **no health data in the
 * journal.** Not a field, not a count of fields, not « the allergies
 * section was filled in ». A journal entry here carries the member's
 * numeric id and nothing else, because that is the most that can be said
 * without saying something about a child's health. The same goes for every
 * exception and every message this class could produce — which is why it
 * produces none.
 *
 * Why journal at all, then: « Tout effacer » destroys data irreversibly,
 * and a site that cannot say *that it happened* cannot answer a family
 * asking why their sheet is gone. The id alone answers that. The consent to
 * keep a sheet (issue #1671) is journaled for the mirror reason: a family
 * asking when they agreed, or the unit asked to show that they did.
 */
class HealthSheetService
{
    private const JOURNAL_CATEGORY = 'official_documents';

    public function __construct(
        private readonly HealthSheetRepository $repository,
        private readonly ?JournalService $journal = null,
        private readonly ?SettingService $settings = null
    ) {
    }

    /**
     * How long a sheet is kept after its last use, in months — what the
     * consent box tells the person ticking it, read from the same setting
     * the purge applies.
     */
    public function retentionMonths(): int
    {
        return PurgeHealthSheetsHandler::monthsFrom($this->settings);
    }

    /**
     * This member's sheet — an empty one when they have none, so the screen
     * has a form to draw either way.
     */
    public function forMember(int $memberId): HealthSheet
    {
        return $this->repository->findForMember($memberId) ?? HealthSheet::empty();
    }

    /**
     * Whether this member has a stored sheet at all, and when it was last
     * used — what the member page needs to say « commencée le 12 mars »
     * beside a link, without reading a single answer.
     */
    public function lastUsedAt(int $memberId): ?\DateTimeImmutable
    {
        return $this->repository->lastUsedAt($memberId);
    }

    /**
     * Whether this member has a stored sheet at all — what decides whether
     * the screen asks for the consent to keep one (issue #1671).
     */
    public function hasSheet(int $memberId): bool
    {
        return $this->repository->exists($memberId);
    }

    /** When the consent to keep this member's sheet was given, if one was. */
    public function consentGivenAt(int $memberId): ?\DateTimeImmutable
    {
        return $this->repository->consentGivenAt($memberId);
    }

    /**
     * Save what the family typed — or refuse, when this would CREATE a sheet
     * and nobody ticked the consent box (issue #1671).
     *
     * A sheet is health data (GDPR art. 9), kept only with the explicit
     * consent of the person saving it (art. 9.2.a). So:
     *
     * - **a sheet that exists** is replaced, with or without the box: the
     *   consent was given when it was created, and is not asked again at
     *   every edit. A sheet saved before the box existed is such a sheet.
     * - **no sheet yet** needs `$consent`: without it nothing is written and
     *   `false` comes back, which is how the controller knows to say why.
     *   The check is the engine's (`replace()` is one `UPDATE`), so a sheet
     *   erased while the form was open is not silently recreated without
     *   the consent that went with it.
     * - **the consent is recorded with the row**, on the account that
     *   saved, and journaled once as `health_sheet_consent_given` with the
     *   member id and the account — like the erasure, never a value or a
     *   field name.
     *
     * Everything else about a save stays unjournaled: the only interesting
     * thing to say about it would be what changed, which is precisely what
     * must never be written down.
     *
     * @return bool whether the sheet was written
     */
    public function save(
        int $memberId,
        HealthSheet $sheet,
        \DateTimeImmutable $now,
        bool $consent = false,
        ?int $userAccountId = null
    ): bool {
        if (!$consent) {
            return $this->repository->replace($memberId, $sheet, $now);
        }

        $created = $this->repository->save($memberId, $sheet, $now, true, $userAccountId);

        if ($created) {
            $this->journal?->log(
                self::JOURNAL_CATEGORY,
                'health_sheet_consent_given',
                'info',
                'Consentement à la conservation de la fiche santé donné',
                // The id, and nothing else. Never a field name, never a
                // count of what was in it.
                ['member_id' => $memberId],
                $userAccountId
            );
        }

        return true;
    }

    /**
     * « Tout effacer » — the family asking the site to stop holding their
     * child's health data.
     *
     * Journaled with the member id alone, and only when something was
     * actually removed: an entry for a sheet that was not there would say
     * « this family cleared their data » about a family that had none.
     */
    public function clear(int $memberId, ?int $userAccountId = null): bool
    {
        $removed = $this->repository->delete($memberId);

        if ($removed) {
            $this->journal?->log(
                self::JOURNAL_CATEGORY,
                'health_sheet_cleared',
                'info',
                'Fiche santé effacée par la famille',
                // The id, and nothing else. Never a field name, never a
                // count of what was in it.
                ['member_id' => $memberId],
                $userAccountId
            );
        }

        return $removed;
    }

    /**
     * The retention purge: forget every sheet no family has touched since
     * the cutoff.
     *
     * Journaled one entry per member, carrying **the member id and nothing
     * else** — the same shape as `clear()`, and for the same reason. A
     * family asking why their child's sheet is empty deserves an answer,
     * and « la conservation l'a effacée le 3 mars » is one; anything about
     * what the sheet contained would be the purge writing down the health
     * data it exists to destroy.
     *
     * Silent towards the family, per the chantier: no notification, no
     * warning beforehand. The journal is the site's own record, not a
     * message to anybody.
     *
     * @return list<int> the member ids whose sheets were removed
     */
    public function purgeUnusedSince(\DateTimeImmutable $cutoff, int $retentionMonths): array
    {
        $memberIds = $this->repository->deleteUnusedSince($cutoff);

        foreach ($memberIds as $memberId) {
            $this->journal?->log(
                self::JOURNAL_CATEGORY,
                'health_sheet_purged',
                'info',
                'Fiche santé effacée par la conservation après ' . $retentionMonths . ' mois sans usage',
                // The id, and nothing else. Never a field name, never a
                // count of what was in it, never a date of birth.
                ['member_id' => $memberId],
                null
            );
        }

        return $memberIds;
    }

    /**
     * Who opened a sheet, and who produced its document (issue #2021): the
     * member and the account, never anything the sheet says.
     */
    public function recordOpened(int $memberId, ?int $userAccountId): void
    {
        $this->recordAccess('health_sheet_opened', 'Fiche santé ouverte', $memberId, $userAccountId);
    }

    public function recordPrinted(int $memberId, ?int $userAccountId): void
    {
        $this->recordAccess('health_sheet_printed', 'PDF de la fiche santé produit', $memberId, $userAccountId);
    }

    private function recordAccess(string $event, string $description, int $memberId, ?int $userAccountId): void
    {
        $this->journal?->log(
            self::JOURNAL_CATEGORY,
            $event,
            'security',
            $description,
            ['member_id' => $memberId],
            $userAccountId
        );
    }

    /**
     * Say that this sheet is still in use — called when a document is
     * generated from it (IT-04), which postpones the retention purge
     * exactly as retyping it would.
     */
    public function markUsed(int $memberId, \DateTimeImmutable $now): void
    {
        $this->repository->touch($memberId, $now);
    }
}
