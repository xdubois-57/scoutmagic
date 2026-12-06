<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\ExternalSource;

/**
 * The register of every page outside this site that the site depends on
 * (issue #355): the federation's pages whose content feeds a feature or a
 * shipped default, and the provider consoles and legal pages a help text
 * sends an administrator to.
 *
 * WHY A REGISTER. When lesscouts.be moves a page nothing here notices: the
 * « Chercher les montants » button just stops finding anything, and a
 * default link starts answering 404 on every installed site. So every such
 * URL is listed once, here, with where it is used and what it must still
 * say, and three things read the list:
 *
 * - `scripts/check-external-sources.php`, which fetches each page and
 *   exits non-zero on any divergence — run by the sixth release gate and by
 *   the weekly `.github/workflows/external-sources-check.yml` (« fixe le
 *   backlog » used to run it at its start; issue #923 took it out, the
 *   divergence issues it files now wait for Ready like any other);
 * - `Tests\Architecture\ExternalSourcesAreRegisteredTest`, which refuses a
 *   federation or console URL anywhere in shipped code that is not listed
 *   here, a listed file that no longer names its URL, and a shipped
 *   default (`module.json`, `schema/core.sql`) that differs from the value
 *   below — those two cannot reference PHP, so they are pinned instead;
 * - the code itself, wherever it can: the federal URLs are read from the
 *   constants below rather than written out again.
 *
 * Out of scope on purpose, as the issue says: API endpoints, map tiles and
 * example URLs. A dead endpoint fails its own feature loudly; a dead help
 * link or a moved federation page fails nobody but the reader.
 */
final class ExternalSources
{
    /** Read by the fees module's « Chercher les montants » button. */
    public const FEES_PAGE = 'https://www.lesscouts.be/fr/ressources-scouts/administratif-1/'
        . 'inscriptions-et-cotisations/inscriptions-et-cotisations';

    /** Default explanation link of every age branch. */
    public const SCOUT_PATH_PAGE = 'https://lesscouts.be/fr/site-parents/le-parcours-scout';

    /** The federation's data protection policy, named by the RGPD page. */
    public const DATA_PROTECTION_PAGE = 'https://www.lesscouts.be/fr/ressources-scouts/administratif-1/'
        . 'web-et-vie-privee/protection-des-donnees-personnelles';

    /** Linked from the federation logo on the contact page. */
    public const FEDERATION_PAGE = 'https://lesscouts.be/fr/le-scoutisme/la-federation-les-scouts';

    /**
     * Where to sew the insignia on the uniform, branch by branch (issue
     * #473): linked from the sections page, from the branch card of a
     * member's page, and from the help topic `ou-placer-les-insignes`.
     *
     * The ARTICLE, never the PDF it embeds: `lesscouts.be/api/file/<id>` is
     * an internal file id that dies the day the federation re-uploads the
     * document, while the article is the address it maintains. The same for
     * every unit, so a constant rather than a setting — a move is a release,
     * like the other federal pages above.
     */
    public const INSIGNIA_PLACEMENT_PAGE = 'https://lesscouts.be/fr/news/uniforme-ou-coudre-les-ecussons';

    /** The id of the one source the checker extracts the federal scale from. */
    public const FEES_PAGE_ID = 'federal-fees';

    private const LLM_CONFIG = 'modules/llm_connector/views/config/index.html.twig';
    private const STORAGE_FORM = 'core/View/templates/config/storage/location_form.html.twig';
    /** The privacy notice the `/rgpd` page publishes by default (chantier RGPD, IT-05). */
    private const PRIVACY_NOTICE = 'core/Privacy/Notice/PrivacyNotice.php';
    /** The core's privacy documentation, moved there from the former default page. */
    private const PRIVACY_CORE = 'docs/privacy/core.md';

    /**
     * Every registered source, federation first.
     *
     * @return list<ExternalSource>
     */
    public static function all(): array
    {
        return [...self::federal(), ...self::providers()];
    }

    public static function byId(string $id): ?ExternalSource
    {
        foreach (self::all() as $source) {
            if ($source->id === $id) {
                return $source;
            }
        }

        return null;
    }

    public static function byUrl(string $url): ?ExternalSource
    {
        foreach (self::all() as $source) {
            if ($source->url === $url) {
                return $source;
            }
        }

        return null;
    }

    /**
     * @return list<ExternalSource>
     */
    private static function federal(): array
    {
        return [
            new ExternalSource(
                id: self::FEES_PAGE_ID,
                url: self::FEES_PAGE,
                kind: ExternalSourceKind::Content,
                purpose: 'Federal fees page: read by « Chercher les montants » (Justesse des tarifs), '
                    . 'source of the normal, couple and family amounts, and of the scale shipped with the site.',
                usedIn: [
                    'modules/fees/data/federal-scale.json',
                    'modules/fees/module.json',
                    'modules/fees/src/Service/FederalScaleLookupService.php',
                ],
                expectedContent: ['Inscriptions et cotisations', 'Cotisation normale'],
                dependentDefault: 'setting fees_federal_scale_url (modules/fees/module.json)',
                // FederalScaleLookupService::fetchPage() refuses redirects on
                // purpose, so a redirect here breaks the button as surely as
                // a 404 would.
                redirectIsDivergence: true,
            ),
            new ExternalSource(
                id: 'federal-scout-path',
                url: self::SCOUT_PATH_PAGE,
                kind: ExternalSourceKind::Content,
                purpose: 'The scout path explained to parents: default explanation link of every age branch.',
                usedIn: ['schema/core.sql'],
                expectedContent: ['Le parcours scout'],
                dependentDefault: 'column default age_branches.explanation_url (schema/core.sql)',
            ),
            new ExternalSource(
                id: 'federal-data-protection',
                url: self::DATA_PROTECTION_PAGE,
                kind: ExternalSourceKind::Content,
                purpose: 'The federation\'s data protection policy, cited by the privacy notice, its AI prompt '
                    . 'and the core\'s privacy documentation.',
                usedIn: ['core/View/RgpdContentService.php', self::PRIVACY_NOTICE, self::PRIVACY_CORE],
                expectedContent: ['Protection des données personnelles'],
                dependentDefault: 'default privacy notice (core/Privacy/Notice/PrivacyNotice.php)',
            ),
            new ExternalSource(
                id: 'federal-federation',
                url: self::FEDERATION_PAGE,
                kind: ExternalSourceKind::Content,
                purpose: 'Presentation of the federation, linked from the logo on the contact page.',
                usedIn: ['core/Http/Controller/PageController.php'],
                expectedContent: ['La fédération Les Scouts'],
            ),
            new ExternalSource(
                id: 'federal-insignia-placement',
                url: self::INSIGNIA_PLACEMENT_PAGE,
                kind: ExternalSourceKind::Content,
                purpose: 'Where to sew the insignia on the uniform, by branch: linked from the sections page, '
                    . 'the branch card of a member\'s page and the help topic ou-placer-les-insignes.',
                usedIn: [
                    'core/Http/Controller/PageController.php',
                    'core/Member/MemberPageService.php',
                    'docs/help/ou-placer-les-insignes.md',
                ],
                expectedContent: ['où coudre les écussons'],
            ),
            self::link(
                'federal-adult-quality-code',
                'https://www.lesscouts.be/fr/le-scoutisme/la-federation-les-scouts/les-positions-federales/'
                    . 'code-qualite-des-adultes',
                'The federation\'s quality code for adults, linked from the core\'s privacy documentation.',
                [self::PRIVACY_CORE]
            ),
            self::link(
                'federal-data-protection-file',
                'https://lesscouts.be/api/file/3240',
                'The federation\'s data protection document, linked from the core\'s privacy documentation.',
                [self::PRIVACY_CORE]
            ),
            self::link(
                'federal-desk',
                'https://desk.lesscouts.be',
                'Desk, the federation\'s membership application, named by the core\'s privacy documentation.',
                [self::PRIVACY_CORE]
            ),
            self::link(
                'osrm-demo-server-policy',
                'https://github.com/Project-OSRM/osrm-backend/wiki/Demo-server',
                'The usage policy of OSRM\'s demonstration server, which the carpool form asks for a driving '
                    . 'time (#703): one request per second, non-commercial use, no guarantee. The endpoint '
                    . 'itself is out of this register\'s scope; the terms it is used under are not.',
                ['core/Geo/RoutingService.php', 'modules/camps/PRIVACY.md']
            ),
            self::link(
                'federal-home',
                'https://www.lesscouts.be',
                'The federation\'s home page, named by the core\'s privacy documentation.',
                [self::PRIVACY_CORE]
            ),
        ];
    }

    /**
     * @return list<ExternalSource>
     */
    private static function providers(): array
    {
        return [
            self::link('anthropic-console', 'https://console.anthropic.com/', 'Anthropic console', [self::LLM_CONFIG]),
            self::link(
                'anthropic-api-keys',
                'https://console.anthropic.com/settings/keys',
                'Anthropic API keys page',
                [self::LLM_CONFIG]
            ),
            self::link(
                'anthropic-privacy',
                'https://www.anthropic.com/legal/privacy',
                'Anthropic privacy policy',
                [self::LLM_CONFIG]
            ),
            self::link(
                'anthropic-commercial-terms',
                'https://www.anthropic.com/legal/commercial-terms',
                'Anthropic commercial terms',
                [self::LLM_CONFIG]
            ),
            self::link(
                'anthropic-privacy-short',
                'https://www.anthropic.com/privacy',
                'Anthropic privacy policy (short address)',
                ['modules/llm_connector/PRIVACY.md']
            ),
            self::link('mistral-console', 'https://console.mistral.ai/', 'Mistral console', [self::LLM_CONFIG]),
            self::link(
                'mistral-api-keys',
                'https://console.mistral.ai/api-keys',
                'Mistral API keys page',
                [self::LLM_CONFIG]
            ),
            self::link(
                'mistral-privacy',
                'https://legal.mistral.ai/terms/privacy-policy',
                'Mistral privacy policy',
                [self::LLM_CONFIG]
            ),
            self::link(
                'mistral-dpa',
                'https://legal.mistral.ai/terms/data-processing-addendum',
                'Mistral data processing addendum',
                [self::LLM_CONFIG]
            ),
            self::link(
                'mistral-terms-privacy',
                'https://mistral.ai/terms/#privacy-policy',
                'Mistral privacy policy (terms page anchor)',
                ['modules/llm_connector/PRIVACY.md']
            ),
            self::link('scaleway-console', 'https://console.scaleway.com/', 'Scaleway console', [self::LLM_CONFIG]),
            self::link(
                'scaleway-api-keys',
                'https://console.scaleway.com/iam/api-keys',
                'Scaleway IAM API keys',
                [self::LLM_CONFIG, self::STORAGE_FORM]
            ),
            self::link(
                'scaleway-buckets',
                'https://console.scaleway.com/object-storage/buckets',
                'Scaleway Object Storage buckets',
                [self::STORAGE_FORM]
            ),
            self::link(
                'scaleway-applications',
                'https://console.scaleway.com/iam/applications',
                'Scaleway IAM applications',
                [self::STORAGE_FORM]
            ),
            self::link(
                'scaleway-policies',
                'https://console.scaleway.com/iam/policies',
                'Scaleway IAM policies',
                [self::STORAGE_FORM]
            ),
            self::link(
                'scaleway-privacy',
                'https://www.scaleway.com/en/privacy-policy/',
                'Scaleway privacy policy',
                [self::LLM_CONFIG, 'modules/llm_connector/PRIVACY.md', 'modules/gallery/PRIVACY.md']
            ),
            self::link(
                'scaleway-contracts',
                'https://www.scaleway.com/en/contracts/',
                'Scaleway contracts',
                [self::LLM_CONFIG]
            ),
            self::link(
                'scaleway-model-catalogue',
                'https://www.scaleway.com/en/docs/generative-apis/reference-content/supported-models/',
                'Scaleway supported models and their modalities',
                ['modules/llm_connector/src/Provider/ScalewayModelCapabilities.php']
            ),
            self::link(
                'hetzner-console',
                'https://console.hetzner.cloud/',
                'Hetzner Cloud console (Object Storage)',
                [self::STORAGE_FORM]
            ),
            self::link(
                'cloudflare-dashboard',
                'https://dash.cloudflare.com/',
                'Cloudflare dashboard (R2)',
                [self::STORAGE_FORM]
            ),
            self::link(
                'cloudflare-privacy',
                'https://www.cloudflare.com/privacypolicy/',
                'Cloudflare privacy policy',
                ['modules/gallery/PRIVACY.md']
            ),
            self::link(
                'ovh-manager',
                'https://www.ovh.com/manager/',
                'OVHcloud manager (Object Storage)',
                [self::STORAGE_FORM]
            ),
            self::link(
                'ovh-create-app',
                'https://eu.api.ovh.com/createApp/',
                'OVH API application creation (SOS Staff d\'U telephony)',
                ['modules/sos_staff/views/config.html.twig']
            ),
            self::link(
                'google-cloud-console',
                'https://console.cloud.google.com/',
                'Google Cloud console (Drive backup OAuth client)',
                [self::STORAGE_FORM]
            ),
            self::link(
                'google-app-passwords',
                'https://myaccount.google.com/apppasswords',
                'Google app passwords (inbound mail over IMAP)',
                ['modules/inbound_mail/views/config/mailbox_form.html.twig']
            ),
        ];
    }

    /**
     * @param list<string> $usedIn
     */
    private static function link(string $id, string $url, string $purpose, array $usedIn): ExternalSource
    {
        return new ExternalSource($id, $url, ExternalSourceKind::Link, $purpose, $usedIn);
    }
}
