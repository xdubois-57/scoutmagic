<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Module;

/**
 * Optional hook the calendar module implements so the home page's « Bien
 * démarrer dans votre unité » card (Core\GettingStarted, ARCHITECTURE.md
 * §8.131, #1812) can offer « Abonner mon calendrier » without core
 * depending on the module. Registered in public/index.php only while
 * `calendar` is enabled: with the module off, nothing implements it and the
 * card simply has no calendar line — absent, never greyed out.
 *
 * Same §7.4 precedent as Core\Module\HomeBannerProvider.
 */
interface GettingStartedCalendarProvider
{
    /**
     * Where a signed-in visitor subscribes their own agenda to their
     * personal feed — the page and the anchor of that block — or null when
     * this visitor has no such subscription to make, which includes an
     * agenda the module presumes already subscribed (#1867). Asked on every
     * home page: the answer is derived, never stored by the core, so
     * « Revoir les astuces » cannot override it.
     *
     * The URL is the page's, never the feed's: the personal feed link is a
     * secret (calendar_personal_tokens) and must not be printed anywhere it
     * was not asked for.
     */
    public function subscriptionPageUrl(): ?string;
}
