<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;

/**
 * « La politique de protection des données est à revoir » (chantier RGPD,
 * IT-07, « Décidé »): once the unit published a text of its own, the site
 * no longer fills it — so when the facts change under it (a module
 * enabled, a new sub-processor, a duration changed), somebody has to be
 * told. The text is never changed by the site.
 *
 * Nothing while the living notice is in force: it follows the facts by
 * itself. Gone once the text is saved again or « Confirmer la relecture »
 * is pressed, since the facts it was reviewed against are then today's.
 */
final class PolicyReviewAttentionProvider implements AttentionPointProvider
{
    public function __construct(private readonly PrivacyPolicyService $policy)
    {
    }

    public function sourceLabel(): string
    {
        return 'Cœur';
    }

    /** @return AttentionPoint[] */
    public function collect(int $scoutYearId): array
    {
        $why = match ($this->policy->reviewReason()) {
            PrivacyPolicyService::REVIEW_FACTS_CHANGED => 'Depuis que l\'unité a enregistré son propre texte, ce '
                . 'que le site déclare a changé : un module activé ou désactivé, un prestataire ajouté ou retiré, '
                . 'une durée de conservation modifiée. Le site ne met jamais ce texte à jour lui-même : la page '
                . 'publique peut ne plus dire vrai.',
            PrivacyPolicyService::REVIEW_NOT_RECORDED => 'La politique publiée est le texte de l\'unité, enregistré '
                . 'sans que le site ait pu noter les faits sur lesquels il repose — avant la nouvelle notice, ou un '
                . 'jour où un module ne répondait pas. Le site ne le met jamais à jour '
                . 'lui-même : relisez-le face à la notice remplie par le site.',
            default => null,
        };
        if ($why === null) {
            return [];
        }

        return [
            new AttentionPoint(
                title: 'La politique de protection des données est à revoir',
                why: $why,
                actionLabel: 'Revoir la politique',
                actionUrl: '/config/rgpd'
            ),
        ];
    }
}
