<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasurePreviewReport;

/**
 * What erasing the person a request names would do, as the confirmation
 * screen shows it (chantier RGPD, IT-11): the engine's preview, its counts,
 * and the token the confirmation posts back.
 *
 * The token is the SHA-256 of the request's id, its revision and the
 * preview's fingerprint (ErasurePreviewReport::fingerprint()): a
 * confirmation is executed only when the request has not changed and the
 * preview computed again gives the same token — the exact preview that was
 * confirmed, never another.
 */
final class PrivacyRequestErasurePreview
{
    public readonly string $token;

    public readonly int $deleted;

    public readonly int $anonymised;

    public readonly int $kept;

    public readonly int $toCheckByHand;

    /** Some line could not be counted: the totals are lower bounds. */
    public readonly bool $hasUnknownCount;

    public function __construct(
        public readonly PrivacyRequest $request,
        public readonly ErasurePreviewReport $report,
        /** The member is in a scout year not yet ended: the next Desk import recreates their record. */
        public readonly bool $activeMember
    ) {
        $this->token = self::tokenOf($request, $report);
        $this->deleted = $report->countOf(ErasureAction::Delete);
        $this->anonymised = $report->countOf(ErasureAction::Anonymise);
        $this->kept = $report->countOf(ErasureAction::Keep);
        $toCheck = 0;
        $unknown = false;
        foreach ($report->modules as $module) {
            foreach ($module->preview->lines as $line) {
                if ($line->isToCheckByHand()) {
                    $toCheck += $line->count ?? 0;
                }
            }
            $unknown = $unknown || $module->preview->hasUnknownCount();
        }
        $this->toCheckByHand = $toCheck;
        $this->hasUnknownCount = $unknown;
    }

    public static function tokenOf(PrivacyRequest $request, ErasurePreviewReport $report): string
    {
        return hash('sha256', json_encode(
            [$request->id, $request->revision, $report->fingerprint()],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        ));
    }

    public function modules(): int
    {
        return count($this->report->modules);
    }

    /**
     * The sentence the superadmin confirms — the counts of this preview,
     * typed into the checkbox's label and the journal's numbers alike.
     */
    public function summary(): string
    {
        return sprintf(
            '%d donnée(s) supprimée(s), %d anonymisée(s) et %d gardée(s), dans %d partie(s) du site',
            $this->deleted,
            $this->anonymised,
            $this->kept,
            $this->modules()
        );
    }
}
