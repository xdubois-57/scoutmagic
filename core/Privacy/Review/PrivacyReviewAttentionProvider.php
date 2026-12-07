<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Review;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;
use Core\Config\AppClock;
use Core\Privacy\PrivacyOrchestrator;

/**
 * The two attention points of the review (chantier RGPD, IT-09):
 *
 * - « Revoir le registre et la politique RGPD », every year from the
 *   review month until the year's review is confirmed;
 * - « Le registre a changé : la politique RGPD est peut-être à revoir »,
 *   while a change the policy may have to follow waits for a review,
 *   citing what changed.
 *
 * The attention page is open to a « chef d'unité », the register is not:
 * a point names a declared processing by the site's own words, a
 * processing of the unit's only as such — its name is the unit's text,
 * which may name somebody — and never a text. Both lead to
 * Configuration › RGPD › Revue, whose action the attention page hides
 * from whoever cannot open it.
 */
final class PrivacyReviewAttentionProvider implements AttentionPointProvider
{
    public const ACTION_URL = '/config/rgpd/revue';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock today, AppClock::now() by default
     */
    public function __construct(
        private readonly PrivacyReviewService $review,
        private readonly PrivacyOrchestrator $privacy,
        ?\Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => AppClock::now();
    }

    public function sourceLabel(): string
    {
        return 'Cœur';
    }

    /** @return AttentionPoint[] */
    public function collect(int $scoutYearId): array
    {
        $points = [];
        $now = ($this->clock)();
        if ($this->review->isDue($now)) {
            $points[] = $this->annualPoint();
        }
        $changes = $this->review->pendingChanges();
        if (!$changes->isEmpty()) {
            $points[] = new AttentionPoint(
                title: 'Le registre a changé : la politique RGPD est peut-être à revoir',
                why: $this->citation($changes) . ' La politique publiée ne reprend pas d\'elle-même ce que '
                    . 'l\'unité écrit au registre : vérifiez si elle doit le dire, modifiez-la au besoin, puis '
                    . 'confirmez la revue.',
                actionLabel: 'Faire la revue',
                actionUrl: self::ACTION_URL
            );
        }

        return $points;
    }

    private function annualPoint(): AttentionPoint
    {
        $last = $this->review->lastReview();
        $month = PrivacyReviewService::MONTHS[$this->review->reviewMonth()];

        return new AttentionPoint(
            title: 'Revoir le registre et la politique RGPD',
            why: ($last === null
                    ? 'Le registre des activités de traitement et la politique RGPD n\'ont encore jamais été revus '
                        . 'dans le site.'
                    : 'La dernière revue confirmée est celle de ' . $last->year . '.')
                . ' Chaque année, à partir de ' . $month . ', l\'unité vérifie qu\'ils décrivent encore ce '
                . 'qu\'elle fait réellement, et les met à jour si nécessaire. Ce point reste affiché jusqu\'à la '
                . 'confirmation de la revue de l\'année.',
            actionLabel: 'Faire la revue',
            actionUrl: self::ACTION_URL
        );
    }

    /**
     * « Depuis la dernière revue, le registre a changé : la finalité et les
     * destinataires de « Gestion des membres » (Cœur) ; la finalité d'un
     * traitement propre à l'unité. »
     */
    private function citation(RegisterPolicyChanges $changes): string
    {
        $names = $this->declaredNames();
        $parts = [];
        $unitKeys = [];
        $unitCount = 0;
        foreach ($changes->entries() as $reference => $keys) {
            $target = RegisterPolicyChanges::parse($reference);
            if (is_array($target)) {
                $parts[] = RegisterPolicyChanges::cite($keys)
                    . (isset($names[$reference])
                        ? ' de ' . $names[$reference]
                        : ' d\'un traitement que le site ne déclare plus');
            } else {
                $unitCount++;
                $unitKeys = [...$unitKeys, ...$keys];
            }
        }
        if ($unitCount > 0) {
            $parts[] = RegisterPolicyChanges::cite(array_values(array_filter(
                array_keys(RegisterPolicyChanges::LABELS),
                static fn (string $key): bool => in_array($key, $unitKeys, true)
            ))) . ($unitCount === 1 ? ' d\'un traitement propre à l\'unité' : ' de ' . $unitCount
                . ' traitements propres à l\'unité');
        }
        if ($parts === []) {
            // Only changes past the bound, or a record nobody can read.
            return 'Depuis la dernière revue, le registre a changé.';
        }

        return 'Depuis la dernière revue, le registre a changé : ' . implode(' ; ', $parts)
            . ($changes->more > 0 ? ' ; et d\'autres changements' : '') . '.';
    }

    /**
     * « « Gestion des membres » (Cœur) » by reference, for the processings
     * declared today. A module that cannot answer is no reason to stay
     * silent: its processings are then cited without their name.
     *
     * @return array<string, string>
     */
    private function declaredNames(): array
    {
        $names = [];
        foreach ($this->privacy->processings()->modules as $module) {
            foreach ($module->declarations as $declaration) {
                $names[RegisterPolicyChanges::declaredReference($module->moduleId, $declaration->key)] =
                    '« ' . $declaration->name . ' » (' . $module->moduleName . ')';
            }
        }

        return $names;
    }
}
