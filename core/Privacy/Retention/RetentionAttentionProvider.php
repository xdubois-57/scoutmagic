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
        if ($this->retention->formerMembers($cutoff, 1) === [] && $this->retention->unusedAccounts($cutoff, 1) === []) {
            return [];
        }

        return [
            new AttentionPoint(
                title: 'Des anciens membres attendent d\'être effacés',
                why: sprintf(
                    'Leur dernière année scoute s\'est terminée il y a plus de %d ans. Le site ne les efface pas tant '
                        . 'qu\'un super-administrateur n\'a pas relu l\'aperçu de l\'effacement et confirmé.',
                    $years
                ),
                actionLabel: 'Voir l\'aperçu',
                actionUrl: '/config/rgpd/purge'
            ),
        ];
    }
}
