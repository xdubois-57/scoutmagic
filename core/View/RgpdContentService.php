<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\View;

use Core\Config\SettingService;
use Core\ExternalSource\ExternalSources;
use Core\Maintenance\VersionFile;
use Core\Module\ModuleManager;
use Core\Module\SubProcessorProvider;
use Core\Module\SubProcessorView;
use Core\Privacy\Notice\PrivacyNotice;
use Core\Privacy\PrivacyOrchestrator;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmTier;

/**
 * The `/rgpd` page's content: the short privacy notice the site fills in
 * itself (Core\Privacy\Notice\PrivacyNotice, chantier RGPD IT-05), and
 * the AI rewrite of that notice an administrator may ask for.
 *
 * The notice is what is published while the unit has no text of its own
 * (the living notice, chantier RGPD IT-07), and the AI starts from it:
 * there is no second reference text. The detail it no longer carries lives
 * in the repository — docs/privacy/README.md and each module's PRIVACY.md.
 *
 * Which text is in force, and its date, is Core\Privacy\PrivacyPolicyService's
 * (chantier RGPD, IT-06): the notice renders no date of its own, only the
 * placeholder the version's date replaces.
 */
class RgpdContentService
{
    /**
     * The setting carrying the data protection officer's details — empty
     * unless the unit designated one (RgpdConfigController::saveDpo()).
     */
    public const DPO_SETTING = 'privacy_dpo_contact';

    /**
     * Past this many words an AI draft is flagged on the configuration
     * page (chantier RGPD, IT-07, « Décidé »): a generation aims at the
     * notice's size, and the notice itself is held under this ceiling with
     * every module active (PrivacyNoticeTest). Flagged, never refused —
     * the unit reads it and decides.
     */
    public const DRAFT_WORD_CEILING = 1500;

    // How many extra "continue where you stopped" calls generateWithAi()
    // will make if the model's response comes back truncated — see
    // completeWithContinuation(). 2 extra calls (3 total) comfortably
    // covers a full RGPD document even if a single call's real ceiling
    // turns out to be much lower than the requested max_tokens.
    private const MAX_CONTINUATIONS = 2;

    /**
     * The Core\Module\SubProcessorProvider hooks (§7.4) whose modules are
     * enabled — appended after construction because each module's
     * composition-root block runs after this service is built (the same
     * late-attach reason the gallery repository setter this replaces
     * had). This is how core states each module's effective
     * sub-processors without reading any module's tables.
     *
     * @var list<SubProcessorProvider>
     */
    private array $subProcessorProviders = [];

    /**
     * @param PrivacyOrchestrator $privacy where the notice reads the active
     *        modules and their durations — the context's, never one built
     *        here (Tests\Architecture\PrivacyContractIsKeptTest)
     * @param string $version the installed version, for the link to the
     *        documentation at its tag (PrivacyNotice::documentationUrl())
     * @param bool $pushActive whether the site offers notifications on the
     *        device — the notice's sentence on the browser's push service
     */
    public function __construct(
        private ModuleManager $moduleManager,
        private SettingService $settingService,
        private PrivacyOrchestrator $privacy,
        private ?LlmConnectorInterface $llmConnector = null,
        private string $version = VersionFile::UNKNOWN,
        private bool $pushActive = true
    ) {
    }

    public function addSubProcessorProvider(SubProcessorProvider $provider): void
    {
        $this->subProcessorProviders[] = $provider;
    }

    /**
     * The privacy notice, filled in with what this site processes today:
     * published as-is while the unit has no text of its own (the living
     * notice), and the starting point of the AI rewrite.
     */
    public function getDefaultContent(): string
    {
        return $this->notice()->render();
    }

    /**
     * A fingerprint of the facts the notice is built from — the active
     * modules with what each declares (data, recipients, legal bases and
     * the duration in force), the sub-processors engaged and where they
     * process, and the delegate designated, if any — or null when they
     * cannot be read whole: a module whose declarations failed would
     * otherwise read as a change.
     *
     * Not the rendered notice: its wording changes with the software, and
     * its link names the installed version, so a hash of it would ask for
     * a review at every update. What a unit's own text has to follow is
     * the facts — a module enabled, a new sub-processor (chantier RGPD,
     * IT-07, « Décidé ») — and they are compared, never applied: the text
     * is never changed by the site.
     */
    public function factsFingerprint(): ?string
    {
        $processings = $this->privacy->processings();
        if (!$processings->isComplete()) {
            return null;
        }

        $modules = [];
        foreach ($processings->modules as $module) {
            $declarations = [];
            foreach ($module->declarations as $declaration) {
                $declarations[$declaration->key] = [
                    $declaration->dataCategories,
                    $declaration->recipients,
                    $declaration->legalBases,
                    $this->privacy->retentionText($module->moduleId, $declaration),
                ];
            }
            ksort($declarations);
            $modules[$module->moduleId] = $declarations;
        }
        ksort($modules);

        $processors = array_map(
            static fn (SubProcessorView $view): string => $view->category . '|' . $view->name . '|'
                . ($view->transfersOutsideEea ? 'outside' : 'eea'),
            $this->collectSubProcessors()
        );
        sort($processors);

        return hash('sha256', (string) json_encode([
            'modules' => $modules,
            'processors' => $processors,
            // Who, not only whether: a delegate replaced by another is a
            // change the unit's text has to follow. Hashed on its own, so
            // the contact never appears in what is hashed next to it.
            'dpo' => ($dpo = trim((string) $this->settingService->get(self::DPO_SETTING))) === ''
                ? ''
                : hash('sha256', $dpo),
        ]));
    }

    /**
     * The words a reader sees in $html — the measure the notice's own
     * ceiling uses (PrivacyNoticeTest), so a draft and the notice are
     * counted alike.
     */
    public static function wordCount(string $html): int
    {
        // A block boundary separates words; inline markup does not:
        // `Con<strong>fi</strong>dentialité` is one word to a reader.
        $blocks = (string) preg_replace(
            '#<(?:br|hr|/?(?:p|div|h[1-6]|ul|ol|li|dl|dt|dd|table|thead|tbody|tfoot|tr|td|th|caption|blockquote|pre|'
                . 'section|article|header|footer|nav|aside|figure|figcaption|address|details|summary))\\b[^>]*>#i',
            ' ',
            $html
        );
        $text = trim(html_entity_decode(strip_tags($blocks), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $text === '' ? 0 : count(preg_split('/\s+/u', $text) ?: []);
    }

    /**
     * Whether AI generation can actually run — the CAPABLE tier specifically,
     * since that is the only tier this document is ever generated on.
     * isAvailable() alone only says "some tier is configured", so a provider
     * offering only small models passed it and then failed inside complete()
     * with "Aucun modèle assigné au tier « capable »" after the button had
     * already been offered.
     */
    public function isAvailable(): bool
    {
        return $this->llmConnector !== null
            && $this->llmConnector->isTierAvailable(LlmTier::CAPABLE);
    }

    /**
     * Generate RGPD content via AI based on active modules and user prompt.
     *
     * @throws RgpdGenerationException when the AI service is unavailable,
     *         the answer stays truncated, or the produced text does not
     *         designate the deploying unit as data controller — the three
     *         refusals whose French wording the admin is meant to read
     * @throws \RuntimeException on an internal cleanup failure, whose
     *         message is NOT for the admin (see RgpdGenerationException)
     */
    public function generateWithAi(string $userPrompt): string
    {
        if (!$this->isAvailable()) {
            throw new RgpdGenerationException('Service IA non disponible.');
        }

        // Every fact about a module's sub-processors comes from the
        // module itself, through the SubProcessorProvider hook — never
        // from core reading a module's tables.
        $subProcessors = $this->collectSubProcessors();
        $systemPrompt = $this->buildSystemPrompt(
            $this->notice($subProcessors)->render(),
            $subProcessors,
            $userPrompt
        );

        $request = new LlmRequest(
            prompt: "Génère le contenu RGPD complet en HTML en suivant les règles du prompt système.",
            tier: LlmTier::CAPABLE,
            systemPrompt: $systemPrompt,
            // Generous, because nothing is waiting on it any more: this
            // runs inside a scheduled task (Core\View\Task\
            // GenerateRgpdContentHandler), not inside a page load. Ninety
            // seconds was the ceiling a browser could stand, and it was
            // the wrong ceiling for the job — a mid-sized model rewriting
            // a whole notice is minutes of work, and « Timeout lors de
            // l'appel au fournisseur IA » was what an administrator saw
            // for it.
            timeoutSeconds: 600,
            // The full notice this prompt demands can run
            // past LlmConnectorService::DEFAULT_MAX_TOKENS (4096, tuned for
            // short replies) — without this override, every provider was
            // either capped at that default or (Scaleway/Mistral, before
            // they always sent an explicit max_tokens) capped even lower by
            // their own server-side default, silently truncating the
            // response with no way to detect it. Even so, some models cap a
            // single response well below this (or below whatever a very
            // detailed document plus custom instructions needs) — see
            // completeWithContinuation() below, which is what actually
            // guarantees the full document regardless of that per-call
            // ceiling.
            maxTokens: 8192
        );

        // completeWithContinuation() below may issue several sequential
        // calls, each carrying the whole notice, so the provider can take
        // much longer
        // to respond than PHP's default 30s max_execution_time. That limit
        // is a hard script timeout — unlike the provider's own HTTP
        // timeout, it is NOT catchable and would otherwise produce a raw
        // fatal error page instead of a normal exception. The caller
        // raises it too (RgpdGenerationRunner); this stays because the
        // method must be safe to call from anywhere.
        $previousLimit = ini_get('max_execution_time');
        set_time_limit(1800);

        try {
            $content = $this->completeWithContinuation($request);
        } finally {
            set_time_limit((int) $previousLimit);
        }

        try {
            $sanitized = $this->sanitizeHtmlOutput($content);
        } catch (\RuntimeException $e) {
            // Log the raw LLM response to help diagnose the issue
            error_log('RGPD AI Generation Error: ' . $e->getMessage());
            error_log('Raw LLM Response (first 1000 chars): ' . substr($content, 0, 1000));
            throw $e;
        }

        $unitName = $this->settingService->get('site_name') ?: 'Unité scoute';
        if (!$this->hasClearControllerDesignation($sanitized, $unitName)) {
            // The system prompt requires the deploying unit to be named as
            // data controller (never ScoutMagic or its author) — see rule
            // 1 in buildSystemPrompt(). If that didn't happen, the text
            // must not be silently auto-saved and published (see save flow
            // in RgpdConfigController::generate()); surfacing this as an
            // exception routes it through that controller's existing
            // catch-all error handling instead. RgpdGenerationException
            // rather than a plain \RuntimeException so this sentence — which
            // is the actionable half of the whole check — survives the
            // Core\Exception\UserFacingMessage gate at the display site.
            throw new RgpdGenerationException(
                "Le contenu généré ne désigne pas clairement « {$unitName} » comme responsable du traitement — il "
                    . "n'a pas été enregistré. Réessayez, ou complétez les instructions personnalisées pour préciser "
                    . "le nom de l'unité."
            );
        }

        return $sanitized;
    }

    /**
     * Simple post-generation sanity check: does the generated text actually
     * name the deploying unit as data controller? Not a full legal review —
     * just a guard against the model silently omitting or genericizing the
     * one thing rule 1 of buildSystemPrompt() requires.
     */
    private function hasClearControllerDesignation(string $content, string $unitName): bool
    {
        $plainText = strip_tags($content);
        if ($unitName === '' || stripos($plainText, $unitName) === false) {
            return false;
        }

        return stripos($plainText, 'responsable du traitement') !== false;
    }

    /**
     * A single call's response can come back truncated (finish_reason
     * "length"/stop_reason "max_tokens") well before the requested
     * max_tokens ceiling if the model/provider enforces a lower per-call
     * cap of its own — no max_tokens value chosen up front can be trusted
     * to always be high enough. This is what actually guarantees the whole
     * document gets generated regardless of that: on truncation, it asks
     * the model (as a plain follow-up single-turn request, same system
     * prompt) to continue writing exactly where it stopped, and
     * concatenates the results, up to self::MAX_CONTINUATIONS extra calls.
     *
     * @throws RgpdGenerationException if still truncated after every continuation
     */
    private function completeWithContinuation(LlmRequest $request): string
    {
        $response = $this->llmConnector->complete($request);
        $accumulated = $response->content;

        $attempts = 0;
        while ($response->truncated && $attempts < self::MAX_CONTINUATIONS) {
            $attempts++;

            $continuationRequest = new LlmRequest(
                tier: $request->tier,
                prompt: "Voici le document HTML généré jusqu'ici, interrompu en cours de génération (peut-être en "
                    . "plein milieu d'une balise ou d'un mot) :\n\n"
                    . $accumulated
                    . "\n\nContinue directement l'écriture EXACTEMENT à partir de là où elle s'est arrêtée, jusqu'à la "
                    . "fin du document (dernière section incluse). Ne répète rien de ce qui précède, ne réécris pas "
                    . "depuis le début, n'ajoute aucun préambule ni commentaire — uniquement la suite du HTML.",
                systemPrompt: $request->systemPrompt,
                timeoutSeconds: $request->timeoutSeconds,
                maxTokens: $request->maxTokens
            );

            $response = $this->llmConnector->complete($continuationRequest);
            $accumulated .= $response->content;
        }

        if ($response->truncated) {
            throw new RgpdGenerationException(
                'La réponse générée a été tronquée malgré ' . (self::MAX_CONTINUATIONS + 1) . ' tentatives. Réessayez, '
                    . 'ou raccourcissez les instructions personnalisées.'
            );
        }

        return $accumulated;
    }

    /**
     * The notice, filled in from the settings, the declarations of the
     * active modules, and the sub-processors the site engages.
     *
     * @param list<SubProcessorView>|null $subProcessors already collected,
     *        or null to collect them here
     */
    private function notice(?array $subProcessors = null): PrivacyNotice
    {
        return new PrivacyNotice(
            $this->unitName(),
            $this->contactAddress(),
            (string) $this->settingService->get(self::DPO_SETTING),
            $this->privacy->processings(),
            $this->privacy->retentionText(...),
            $subProcessors ?? $this->collectSubProcessors(),
            $this->pushActive,
            $this->version
        );
    }

    /**
     * The unit's name as the notice and the register (IT-08) state the
     * controller — `site_name`, « Unité scoute » when it is not set.
     */
    public function unitName(): string
    {
        return (string) ($this->settingService->get('site_name') ?: 'Unité scoute');
    }

    /**
     * The address the notice and the register give for the controller:
     * `contact_email`, else the sender address, else none ('').
     */
    public function contactAddress(): string
    {
        return (string) ($this->settingService->get('contact_email')
            ?: $this->settingService->get('mail_from_address')
            ?: '');
    }

    /**
     * The system prompt: the notice the site produced, the facts it was
     * produced from, and ten rules (chantier RGPD, IT-05). Everything a
     * module used to add to this prompt now lives in the notice, through
     * its declarations and sub-processors, or in its PRIVACY.md.
     *
     * @param list<SubProcessorView> $subProcessors
     */
    private function buildSystemPrompt(string $notice, array $subProcessors, string $userPrompt): string
    {
        $unitName = $this->unitName();
        $contact = $this->contactAddress() !== '' ? $this->contactAddress() : '(non configuré)';
        $dpo = trim((string) $this->settingService->get(self::DPO_SETTING));
        $dpo = $dpo !== '' ? $dpo : 'aucun désigné — la notice n\'en parle pas';
        $modules = implode(', ', array_map(
            static fn($module): string => $module->moduleName,
            array_values(array_filter(
                $this->privacy->processings()->modules,
                static fn($module): bool => $module->moduleId !== 'core'
            ))
        ));
        $processors = '';
        foreach ($subProcessors as $processor) {
            $processors .= "\n  - " . $processor->name . ' — ' . $processor->purpose
                . ($processor->details !== null ? ' (' . $processor->details . ')' : '')
                . ($processor->transfersOutsideEea ? ' — transfert hors EEE possible' : ' — dans l\'EEE');
        }
        $federationPolicyUrl = ExternalSources::DATA_PROTECTION_PAGE;

        return <<<PROMPT
Tu rédiges la notice d'information sur la protection des données (articles 13 et 14 du RGPD) du site d'une unité
scoute belge. Tu pars de la notice de référence ci-dessous, que le site a produite à partir de ce qu'il traite
réellement, et tu l'adaptes aux instructions de l'administrateur.

Faits déclarés par le site :
- Unité, responsable du traitement : {$unitName}, représentée par son Staff d'unité
- Adresse de contact : {$contact}
- Délégué à la protection des données : {$dpo}
- Fédération : Les Scouts ASBL, politique de protection des données : {$federationPolicyUrl}
- Modules actifs : {$modules}
- Prestataires engagés :{$processors}

Règles :
1. Nomme l'unité « {$unitName} » comme « responsable du traitement ». Jamais ScoutMagic, son auteur ni une personne
   physique.
2. Garde chaque mention obligatoire de la notice de référence : responsable et contact, délégué s'il y en a un,
   origine des données, finalités et bases légales, ce qui est obligatoire, destinataires et prestataires, transferts
   hors de l'Union européenne, durées de conservation, décisions automatisées, sécurité et violations de données,
   droits et réclamation auprès de l'Autorité de protection des données, cookies, lien vers la documentation.
3. Ne change aucune durée et n'en invente aucune : reprends celles de la notice de référence.
4. Ne nomme que les prestataires de la notice de référence ou des instructions de l'administrateur, et dis vrai sur
   les transferts hors de l'Espace économique européen, y compris pour un prestataire que l'administrateur ajoute.
5. N'ajoute aucun détail d'implémentation : ni table, ni module, ni réglage, ni fichier, ni algorithme.
6. Suis les instructions de l'administrateur : elles priment sur la notice de référence, sauf sur les règles 1 à 4.
7. Ne demande jamais d'accepter la notice : elle informe, elle ne se signe pas.
8. Écris en français, au vouvoiement, simplement et brièvement : pas plus long que la notice de référence.
9. Garde tel quel, en tête, le paragraphe de date et son <span id="rgpd-last-updated">Date de publication</span>.
10. Réponds uniquement par du HTML propre, prêt à insérer dans la page : h2, h3, p, ul, ol, li, table, thead, tbody,
    tr, th, td, strong, em, a. Ni document complet, ni style, ni script, ni bloc de code.

Instructions de l'administrateur :
{$userPrompt}

Notice de référence :
{$notice}
PROMPT;
    }

    /**
     * A file of the repository — a module's PRIVACY.md — at the installed
     * version, as the notice links its documentation.
     */
    public function documentUrl(string $path): string
    {
        return PrivacyNotice::repositoryFileUrl($this->version, $path);
    }

    /** The delegate's details, '' when the unit designated none. */
    public function dpoContact(): string
    {
        return trim((string) $this->settingService->get(self::DPO_SETTING));
    }

    /**
     * The sub-processors the site engages today, as the notice lists them —
     * what the register (chantier RGPD, IT-08) shows as the recipients
     * outside the unit, from the same real configuration.
     *
     * @return list<SubProcessorView>
     */
    public function subProcessors(): array
    {
        return $this->collectSubProcessors();
    }

    /**
     * Every sub-processor the site engages: core's own (the host, the mail
     * relays, the remote backup — Core\Privacy\Notice\CoreSubProcessors,
     * attached by the composition root like a module's) and each enabled
     * module's.
     *
     * @return list<SubProcessorView>
     */
    private function collectSubProcessors(): array
    {
        $views = [];
        foreach ($this->subProcessorProviders as $provider) {
            foreach ($provider->getSubProcessors() as $view) {
                $views[] = $view;
            }
        }
        $phone = $this->phoneProvider();
        if ($phone !== null) {
            $views[] = $phone;
        }

        return $views;
    }

    /**
     * The SOS line's telephony provider, while `sos_staff` is enabled.
     * Only OVH is implemented; the day a second one is, this belongs to
     * the module's own SubProcessorProvider.
     */
    private function phoneProvider(): ?SubProcessorView
    {
        if (!in_array('sos_staff', $this->moduleManager->getEnabledModuleIds(), true)) {
            return null;
        }

        return new SubProcessorView(
            SubProcessorView::CATEGORY_TELEPHONY,
            'OVH Télécom (France, UE)',
            'Acheminement des appels vers le téléphone d\'urgence',
            null,
            false
        );
    }

    /**
     * Sanitize HTML output from AI
     */
    private function sanitizeHtmlOutput(string $html): string
    {
        // Remove markdown code fences if present
        $result = preg_replace('/^```html\s*\n/', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (code fence début)');
        }
        $html = $result;
        
        $result = preg_replace('/\n```\s*$/', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (code fence fin)');
        }
        $html = $result;

        // Remove full document wrappers if present
        $result = preg_replace('/<\?xml[^>]*>\s*/', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (XML)');
        }
        $html = $result;
        
        $result = preg_replace('/<!DOCTYPE[^>]*>\s*/', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (DOCTYPE)');
        }
        $html = $result;
        
        $result = preg_replace('/<html[^>]*>/', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (html tag)');
        }
        $html = $result;
        
        $result = preg_replace('/<\/html>/', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (html close)');
        }
        $html = $result;
        
        $result = preg_replace('/<head>.*?<\/head>/s', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (head)');
        }
        $html = $result;
        
        $result = preg_replace('/<body[^>]*>/', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (body tag)');
        }
        $html = $result;
        
        $result = preg_replace('/<\/body>/', '', $html);
        if ($result === null) {
            throw new \RuntimeException('Erreur regex lors du nettoyage du HTML généré (body close)');
        }
        $html = $result;

        return trim($html);
    }
}
