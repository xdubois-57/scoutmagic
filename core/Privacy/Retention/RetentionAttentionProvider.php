<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Retention;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;

/**
 * « Des anciens membres attendent d'être effacés » (RGPD chantier, IT-04):
 * the retention purge erases nobody by the duration until a superadmin has
 * seen its preview and confirmed it, so somebody has to be told there is
 * something to see. Nothing while confirmed, or while nobody is past the
 * duration. Two short queries, each stopped at its first row.
 */
final class RetentionAttentionProvider implements AttentionPointProvider
{
    public function __construct(
        private readonly FormerMemberRetention $retention,
        private readonly \DateTimeImmutable $now = new \DateTimeImmutable()
    ) {
    }

    public function sourceLabel(): string
    {
        return 'Cœur';
    }

    /** @return AttentionPoint[] */
    public function collect(int $scoutYearId): array
    {
        $years = $this->retention->years();
        if ($this->retention->isConfirmedFor($years)) {
            return [];
        }
        $cutoff = $this->retention->cutoff($this->now, $years);
        $members = $this->retention->formerMembers($cutoff, 1) !== [];
        $accounts = $this->retention->unusedAccounts($cutoff, 1) !== [];
        if (!$members && !$accounts) {
            return [];
        }
        // Said of what was found: an account that never belonged to a
        // member has no last scout year.
        $who = match (true) {
            $members && $accounts => sprintf(
                'Des anciens membres dont la dernière année scoute s\'est terminée il y a plus de %d ans, et des '
                    . 'comptes d\'accès inutilisés depuis aussi longtemps qu\'aucune fiche gardée ne porte, attendent '
                    . 'd\'être effacés.',
                $years
            ),
            $members => sprintf(
                'Des anciens membres dont la dernière année scoute s\'est terminée il y a plus de %d ans attendent '
                    . 'd\'être effacés.',
                $years
            ),
            default => sprintf(
                'Des comptes d\'accès inutilisés depuis plus de %d ans, qu\'aucune fiche gardée ne porte, attendent '
                    . 'd\'être effacés.',
                $years
            ),
        };

        return [
            new AttentionPoint(
                title: $members
                    ? 'Des anciens membres attendent d\'être effacés'
                    : 'Des comptes inutilisés attendent d\'être effacés',
                why: $who . ' Le site ne les efface pas tant qu\'un super-administrateur n\'a pas relu l\'aperçu '
                    . 'de l\'effacement et confirmé.',
                actionLabel: 'Voir l\'aperçu',
                actionUrl: '/config/rgpd/purge'
            ),
        ];
    }
}
