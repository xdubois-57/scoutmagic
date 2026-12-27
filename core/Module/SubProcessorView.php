<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Module;

/**
 * One EFFECTIVE sub-processor a module's current configuration engages,
 * as the privacy notice and the RGPD page's generation prompt state it.
 *
 * Presentation-ready, like every DTO in this folder, and in French: the
 * module hands over the processor's name with its location already
 * worded (« Anthropic (États-Unis, hors UE) »), never its own driver or
 * provider vocabulary — core never learns what an `s3_provider` is.
 */
final class SubProcessorView
{
    /**
     * The closed category vocabulary, declared by core because the RGPD
     * generation prompt has to BRANCH on it (which reference section a
     * processor belongs to) — the same "small set of constants core
     * declares, and the module maps onto" rule as
     * MemberSettledPaymentView's statuses (docs/module-development.md
     * § Filling a block).
     */
    public const CATEGORY_AI = 'ai';
    public const CATEGORY_MEDIA_STORAGE = 'media_storage';

    /**
     * The receiving installation's automated GitHub triage reading an
     * anonymised diagnostic extract (ARCHITECTURE.md §8.49sexies): two
     * processors at once — GitHub's runner and the AI provider behind
     * the triage — declared by `support_dashboard` while its triage
     * token is configured, and by nothing else.
     */
    public const CATEGORY_ISSUE_TRIAGE = 'issue_triage';

    /**
     * Publishing to the unit's own Facebook Page or Instagram account
     * (module `social`, ARCHITECTURE.md §8.122): Meta receives what an
     * administrator chose to publish, and nothing else.
     */
    public const CATEGORY_SOCIAL_PUBLISHING = 'social_publishing';

    /**
     * Declared by core itself (Core\Privacy\Notice\CoreSubProcessors),
     * never by a module: the server that hosts the site, the relays that
     * send its mail, and the remote copy of its backups.
     */
    public const CATEGORY_HOSTING = 'hosting';
    public const CATEGORY_MAIL_RELAY = 'mail_relay';
    public const CATEGORY_BACKUP = 'backup';

    /**
     * The reputation service the application firewall asks about an address
     * that already behaved like a robot (#2108), while one is configured.
     */
    public const CATEGORY_IP_REPUTATION = 'ip_reputation';

    /**
     * The SOS line's telephony provider (module `sos_staff`), still named
     * by core itself (Core\View\RgpdContentService::phoneProvider()).
     */
    public const CATEGORY_TELEPHONY = 'telephony';

    /**
     * @param string $category one of the CATEGORY_* constants
     * @param string $name     the processor and its data location, worded
     *        for the RGPD document — « Hetzner Object Storage
     *        (Allemagne/Finlande, UE) »
     * @param string $purpose  what this unit uses it for, in French —
     *        « Traitement par intelligence artificielle », « Hébergement
     *        des photos et vidéos »
     * @param string|null $details anything the document should state
     *        beyond name and purpose — the AI models in use, a bucket
     *        region. Null when name and purpose say it all.
     * @param bool $transfersOutsideEea whether the data may leave the
     *        European Economic Area with this processor. The notice's
     *        paragraph on transfers is deduced from it (chantier RGPD,
     *        IT-05), so a provider states it for each processor it names.
     *        True by default: a processor whose location nobody checked
     *        is named as a transfer, never hidden as a local one.
     */
    public function __construct(
        public readonly string $category,
        public readonly string $name,
        public readonly string $purpose,
        public readonly ?string $details = null,
        public readonly bool $transfersOutsideEea = true,
    ) {
    }
}
