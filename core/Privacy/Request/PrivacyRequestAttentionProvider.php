<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;
use Core\Config\AppClock;
use Core\View\DateFilterExtension;

/**
 * The deadlines of the data-subject requests (chantier RGPD, IT-10), on
 * the attention page:
 *
 * - « … demande(s) RGPD en retard » while an open request is past its
 *   deadline (urgent, with the oldest deadline);
 * - « … demande(s) RGPD à échéance proche » while one falls due within
 *   {@see PrivacyRequestDeadline::APPROACHING_DAYS} days.
 *
 * **Counts and dates, nothing else.** The attention page is open to a
 * « chef d'unité », the requests are a superadmin's: a point never names
 * the person, the requester, the type or a word of the content — it reads
 * only the dates ({@see PrivacyRequestRepository::openDeadlines()}),
 * nothing decrypted. It leads to Configuration › RGPD › Demandes, whose
 * action the attention page hides from whoever cannot open it.
 */
final class PrivacyRequestAttentionProvider implements AttentionPointProvider
{
    public const ACTION_URL = '/config/rgpd/demandes';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock today, AppClock::now() by default
     */
    public function __construct(
        private readonly PrivacyRequestRepository $requests,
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
        $today = ($this->clock)();
        $overdue = [];
        $approaching = [];
        foreach ($this->requests->openDeadlines() as $dates) {
            $due = PrivacyRequestDeadline::due($dates['received_on'], $dates['extension_notified_on']);
            if (PrivacyRequestDeadline::isOverdue($due, $today)) {
                $overdue[] = $due;
            } elseif (PrivacyRequestDeadline::isApproaching($due, $today)) {
                $approaching[] = $due;
            }
        }

        $points = [];
        if ($overdue !== []) {
            $oldest = min($overdue);
            $count = count($overdue);
            $points[] = new AttentionPoint(
                title: $count === 1
                    ? 'Une demande RGPD a dépassé son échéance'
                    : $count . ' demandes RGPD ont dépassé leur échéance',
                why: ($count === 1 ? 'Son échéance était le ' : 'La plus ancienne échéance était le ')
                    . DateFilterExtension::frenchDate($oldest) . '. Une personne qui exerce ses droits doit recevoir '
                    . 'une réponse dans le mois, ou dans les deux mois de plus dont elle a été informée : '
                    . 'répondez-lui au plus vite, puis notez la réponse et clôturez la demande.',
                actionLabel: 'Voir les demandes',
                actionUrl: self::ACTION_URL,
                dueDate: $oldest,
                severity: AttentionPoint::SEVERITY_URGENT
            );
        }
        if ($approaching !== []) {
            $nearest = min($approaching);
            $count = count($approaching);
            $points[] = new AttentionPoint(
                title: $count === 1
                    ? 'Une demande RGPD arrive à échéance'
                    : $count . ' demandes RGPD arrivent à échéance',
                why: ($count === 1 ? 'Son échéance est le ' : 'La plus proche échéance est le ')
                    . DateFilterExtension::frenchDate($nearest) . '. Répondez avant cette date, ou, si la demande '
                    . 'est complexe et que le premier mois n\'est pas écoulé, annoncez à la personne une '
                    . 'prolongation de deux mois.',
                actionLabel: 'Voir les demandes',
                actionUrl: self::ACTION_URL,
                dueDate: $nearest
            );
        }

        return $points;
    }
}
