<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;

/**
 * Says so when a type that must leave the site reaches nobody (issue
 * #1579).
 *
 * A type declaring {@see NotificationType::$mustLeaveSite} — the
 * operational alerts — exists for the day nobody is looking at the site:
 * the disk is full, the cron has stopped. If no active account it is
 * offered to has a channel that can actually deliver it — every switch
 * off, or push left on alone with no subscribed device — the alert still
 * trips, and goes nowhere. Nothing would ever say so: the one message that
 * could has no reader. This point is that message, on the page an
 * administrator already reads.
 *
 * It asks exactly the question the send asks —
 * {@see NotificationService::hasRecipientForType()} applies the rule of
 * `recipientsForType()`, deactivated accounts and role included — so the
 * page and the pipeline cannot disagree about who would be told.
 *
 * The page is `role_min: admin` and the alerts are for superadmins: the
 * point names a fact about the installation, never an account, so a chef
 * d'unité may read it and ask a superadmin to switch a channel back on.
 */
final class NotificationReachAttentionProvider implements AttentionPointProvider
{
    public function __construct(
        private readonly NotificationService $notifications
    ) {
    }

    public function sourceLabel(): string
    {
        return 'Notifications';
    }

    /**
     * `$scoutYearId` is ignored: who receives the site's own alerts is a
     * fact about the installation, not about a scout year.
     *
     * @return AttentionPoint[]
     */
    public function collect(int $scoutYearId): array
    {
        $points = [];
        foreach ($this->notifications->getAllDeclaredTypes() as $type) {
            if (!$type->mustLeaveSite || $this->notifications->hasRecipientForType($type->id)) {
                continue;
            }

            $points[] = new AttentionPoint(
                title: '« ' . $type->label . ' » n\'atteint plus personne',
                why: 'Aucun compte actif autorisé à la recevoir ne peut la recevoir : ni sur le site, ni par '
                    . 'e-mail, ni par push sur un appareil inscrit. Si le site lui-même tombe en panne, personne ne '
                    . 'sera prévenu. '
                    . 'Un superadministrateur doit rallumer au moins un canal de ce type dans ses préférences '
                    . 'de notification.',
                actionLabel: 'Ouvrir les préférences de notification',
                actionUrl: '/notifications/preferences',
                severity: AttentionPoint::SEVERITY_URGENT
            );
        }

        return $points;
    }
}
