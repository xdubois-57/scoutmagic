<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Service;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;
use Core\Service\DateInput;

/**
 * The telephony provider behind the SOS number, not configured or failing
 * (issue #718 § C point 9).
 *
 * - **Not configured**, while the module is on: no active provider with
 *   every field it needs (ProviderConfigService::getActiveProvider()).
 *   Attention — the duty planning works, the number simply never follows it.
 * - **In trouble**: the last redirect change failed and none has succeeded
 *   since (SosSettingsService::lastRedirectFailureAt()). Urgent: calls may
 *   still ring for whoever held the duty before.
 *
 * - **The person on duty cannot be reached** (issue #1260): their Desk GSM
 *   is no phone number, so the calls go to the default number instead
 *   (SosSettingsService::unreachablePlannedMemberId()). Urgent, for as long
 *   as it is true — the line may be right, and nobody has the duty phone the
 *   planning promised. Names the member, never the number.
 *
 * - **The checks have stopped** (issue #1520): the scheduler has not checked
 *   the line for hours (LineCheckWatch), so no change of duty is applied
 *   either. Urgent, judged on the web request that reads this page.
 *
 * - **A duty nobody will hold** (issue #1520): the planning gives a day of
 *   the coming month to somebody no longer in the Staff d'U with a GSM.
 *   Urgent, named with the date, from what the last check of the line found.
 *
 * - **Nowhere to send the calls** (issue #2039): no Staff d'U member of the
 *   year has a usable GSM, so there is neither a default number nor anybody
 *   a duty could reach. Urgent, read from the roster, so it goes as soon as
 *   a destination exists.
 *
 * - **A default number that no longer holds**, or **Staff d'U GSMs that
 *   are no phone number** (issue #1125): read from the roster of the year,
 *   so a Desk import or a new scout year is taken into account at once.
 *
 * Read from stored facts only — the credentials row, the last outcome and
 * the roster — never by asking the provider where the number points, which the
 * administration page does live and this page must not.
 */
class SosAttentionProvider implements AttentionPointProvider
{
    /**
     * $lineCheck: null skips the « checks have stopped » point (a narrow
     * test, or a caller with no scheduler) — the composition root gives one.
     */
    public function __construct(
        private ProviderConfigService $providerConfig,
        private SosSettingsService $settings,
        private ?LineCheckWatch $lineCheck = null
    ) {
    }

    public function sourceLabel(): string
    {
        return "Téléphone d'urgence";
    }

    public function collect(int $scoutYearId): array
    {
        if ($this->providerConfig->getActiveProvider() === null) {
            return [new AttentionPoint(
                title: "Aucun opérateur téléphonique n'est configuré pour le numéro SOS",
                why: 'Le module est activé et la garde peut être planifiée, mais le site ne peut pas rediriger '
                    . "le numéro SOS : il sonne toujours au même endroit, quelle que soit la personne de garde.",
                actionLabel: "Configurer l'opérateur",
                actionUrl: '/config/sos',
                severity: AttentionPoint::SEVERITY_ATTENTION
            )];
        }

        $points = [];
        if ($this->providerConfig->isSimulatedProviderActive()) {
            $points[] = new AttentionPoint(
                title: 'Opérateur simulé pour le téléphone SOS',
                why: "La téléphonie est simulée : la vraie ligne n'est pas pilotée par le site.",
                actionLabel: "Voir le téléphone d'urgence",
                actionUrl: '/admin/sos',
                severity: AttentionPoint::SEVERITY_ATTENTION
            );
        }

        if ($this->lineCheck !== null && $this->lineCheck->isStale()) {
            $lastCheck = $this->lineCheck->lastCheckAt();
            $points[] = new AttentionPoint(
                title: "Le numéro SOS n'est plus contrôlé automatiquement",
                why: ($lastCheck !== null
                        ? 'Le dernier contrôle automatique de la redirection date du '
                            . $lastCheck->format('d/m/Y à H:i') . ' : '
                        : "Aucun contrôle automatique de la redirection n'a encore eu lieu : ")
                    . "les tâches planifiées du site ne tournent plus, et les changements de garde ne sont plus "
                    . "appliqués. Le numéro SOS reste là où il était. Prévenez l'administration du site (tâche "
                    . 'planifiée du serveur).',
                actionLabel: "Voir le téléphone d'urgence",
                actionUrl: '/admin/sos',
                severity: AttentionPoint::SEVERITY_URGENT
            );
        }

        $failedAt = $this->settings->lastRedirectFailureAt();
        if ($failedAt !== null) {
            $points[] = new AttentionPoint(
                title: 'Le dernier changement de redirection du numéro SOS a échoué',
                why: 'Le ' . $failedAt->format('d/m/Y à H:i') . ", le site n'a pas pu rediriger le numéro vers la "
                    . "personne de garde, et aucun changement n'a réussi depuis : les appels arrivent peut-être "
                    . "encore chez la précédente. Le journal du module donne la cause.",
                actionLabel: "Voir le téléphone d'urgence",
                actionUrl: '/admin/sos',
                severity: AttentionPoint::SEVERITY_URGENT
            );
        }

        $unreachable = $this->unreachableOnDutyPoint($scoutYearId);
        if ($unreachable !== null) {
            $points[] = $unreachable;
        }

        if ($this->settings->invalidStoredTransitionHour() !== null) {
            $points[] = new AttentionPoint(
                title: "L'heure de changement de garde enregistrée n'est pas une heure",
                why: "Le réglage n'est pas au format HH:MM (par exemple 10:00) : les gardes changent à "
                    . SosSettingsService::DEFAULT_TRANSITION_HOUR . ' en attendant. Enregistrez l\'heure voulue '
                    . 'dans les réglages du téléphone d\'urgence.',
                actionLabel: 'Régler l\'heure',
                actionUrl: '/admin/sos/reglages',
                severity: AttentionPoint::SEVERITY_ATTENTION
            );
        }

        $uncovered = $this->uncoveredDutiesPoint($scoutYearId);
        if ($uncovered !== null) {
            $points[] = $uncovered;
        }

        // Nowhere at all says more than « the choice no longer holds », and
        // names the same way out: one point, not two.
        $defaultNumber = $this->noDestinationPoint($scoutYearId) ?? $this->staleDefaultNumberPoint($scoutYearId);
        if ($defaultNumber !== null) {
            $points[] = $defaultNumber;
        }

        $unusable = $this->settings->getStaffWithUnusableMobile($scoutYearId);
        if ($unusable !== []) {
            $points[] = new AttentionPoint(
                title: count($unusable) === 1
                    ? "Un GSM du Staff d'U n'est pas un numéro de téléphone valide"
                    : count($unusable) . " GSM du Staff d'U ne sont pas des numéros de téléphone valides",
                why: 'Dans Desk : ' . implode(', ', array_column($unusable, 'label')) . '. Le numéro SOS ne '
                    . 'peut pas être redirigé vers ces personnes : une garde qui leur est confiée est reportée sur '
                    . "le numéro par défaut, et elles ne peuvent pas être le numéro par défaut. Corrigez le GSM "
                    . 'dans Desk, puis réimportez.',
                actionLabel: "Voir le téléphone d'urgence",
                actionUrl: '/admin/sos',
                severity: AttentionPoint::SEVERITY_ATTENTION
            );
        }

        return $points;
    }

    /**
     * The person planned on duty has a Desk GSM that is no phone number
     * (issue #1260): the line is meant to fall back on the default number —
     * the right thing for the line, the wrong one for whoever was promised
     * the duty phone — and the point says no more than that it cannot be
     * redirected to them, since what the operator accepted is another page's
     * business. Urgent for as long as it holds, and it holds until Desk is
     * corrected and the next hourly pass reads the new GSM.
     */
    private function unreachableOnDutyPoint(int $scoutYearId): ?AttentionPoint
    {
        $memberId = $this->settings->unreachablePlannedMemberId();
        if ($memberId === null) {
            return null;
        }

        $who = $this->settings->labelForMember($memberId, $scoutYearId) ?? 'La personne de garde';

        return new AttentionPoint(
            title: "Le GSM de la personne de garde n'est pas valide",
            why: $who . " est de garde, mais son GSM dans Desk n'est pas un numéro de téléphone valide : "
                . 'le numéro SOS ne peut pas lui être redirigé (il reste sur le numéro par défaut, ou sur '
                . 'son précédent destinataire à défaut). Corrigez le GSM dans Desk, puis réimportez.',
            actionLabel: "Voir le téléphone d'urgence",
            actionUrl: '/admin/sos',
            severity: AttentionPoint::SEVERITY_URGENT
        );
    }

    /**
     * Duties of the coming days given to somebody who is no longer in the
     * Staff d'U of the year with a GSM (issue #1520): the planning still
     * shows them, the line will go to the default number. Read from what
     * the last check of the line found (SosSettingsService::
     * uncoveredDuties()), and urgent: nobody has the duty phone the
     * planning promised.
     */
    private function uncoveredDutiesPoint(int $scoutYearId): ?AttentionPoint
    {
        $duties = $this->settings->uncoveredDuties();
        if ($duties === []) {
            return null;
        }

        $labels = [];
        $lines = [];
        foreach ($duties as $duty) {
            $labels[$duty['member_id']] ??= $this->settings->labelForMember($duty['member_id'], $scoutYearId)
                ?? "un membre qui n'est plus inscrit cette année";
            $lines[] = (DateInput::iso($duty['date'])?->format('d/m/Y') ?? $duty['date'])
                . ' : ' . $labels[$duty['member_id']];
        }

        return new AttentionPoint(
            title: count($duties) === 1
                ? "Une garde SOS n'est pas assurée"
                : count($duties) . ' gardes SOS ne sont pas assurées',
            why: 'Le planning confie ces gardes à une personne qui ne fait plus partie du Staff d\'U avec un GSM '
                . 'dans Desk (' . implode(' ; ', $lines) . ') : ces jours-là, le numéro SOS est redirigé vers le '
                . "numéro par défaut. Confiez la garde à quelqu'un d'autre, ou corrigez Desk puis réimportez.",
            actionLabel: 'Voir le planning',
            actionUrl: '/admin/sos/planning?month=' . substr($duties[0]['date'], 0, 7),
            severity: AttentionPoint::SEVERITY_URGENT
        );
    }

    /**
     * Neither a duty nor a default number can take the calls (issue #2039).
     * The default number falls back on any Staff d'U member with a usable
     * GSM, and a duty only counts for one of them: without a default number,
     * nobody on duty can be reached either, so this one reading is the
     * line's « no destination » (RedirectReconciler::NO_DESTINATION).
     */
    private function noDestinationPoint(int $scoutYearId): ?AttentionPoint
    {
        if ($this->settings->getDefaultNumber($scoutYearId) !== null) {
            return null;
        }

        return new AttentionPoint(
            title: "Le numéro SOS n'a aucun destinataire",
            why: "Aucun membre du Staff d'U de cette année n'a de GSM valide dans Desk : ni une garde ni le "
                . 'numéro par défaut ne peuvent recevoir les appels. La ligne reste où elle était, et les appels '
                . 'peuvent rester sans réponse. Corrigez les GSM dans Desk, puis réimportez.',
            actionLabel: "Voir le téléphone d'urgence",
            actionUrl: '/admin/sos',
            severity: AttentionPoint::SEVERITY_URGENT
        );
    }

    /**
     * The default number a chef d'unité chose no longer holds (issue
     * #1125): the line has fallen back on somebody else, and stays there
     * until somebody confirms or changes the choice. There is always a
     * somebody else here: without one, noDestinationPoint() answered first.
     */
    private function staleDefaultNumberPoint(int $scoutYearId): ?AttentionPoint
    {
        $staleId = $this->settings->staleDefaultNumberMemberId($scoutYearId);
        if ($staleId === null) {
            return null;
        }

        $chosen = $this->settings->labelForMember($staleId, $scoutYearId) ?? 'La personne choisie';
        $usedId = $this->settings->resolveDefaultNumberMemberId($scoutYearId);
        $used = ($usedId !== null ? $this->settings->labelForMember($usedId, $scoutYearId) : null)
            ?? "un autre membre du Staff d'U";

        return new AttentionPoint(
            title: "Le numéro par défaut choisi pour le numéro SOS n'est plus valable",
            // A configuration fact, never a claim about where the line rings
            // now: that is the operator's, and the redirection to the fallback
            // may not have happened yet, or failed (review of #1194).
            why: $chosen . " ne fait plus partie du Staff d'U de cette année avec un GSM utilisable. "
                . "Les jours sans garde, la redirection est désormais prévue vers {$used}."
                . ' Confirmez ce choix ou changez-le dans les réglages.',
            actionLabel: 'Choisir le numéro par défaut',
            actionUrl: '/admin/sos/reglages',
            severity: AttentionPoint::SEVERITY_ATTENTION
        );
    }
}
