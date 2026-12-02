<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\View;

use Core\Config\AppClock;
use Core\Config\SettingService;
use Core\ExternalSource\ExternalSources;
use Core\Module\ModuleManager;
use Core\Module\SubProcessorProvider;
use Core\Module\SubProcessorView;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmTier;

class RgpdContentService
{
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

    public function __construct(
        private ModuleManager $moduleManager,
        private SettingService $settingService,
        private ?LlmConnectorInterface $llmConnector = null
    ) {
    }

    public function addSubProcessorProvider(SubProcessorProvider $provider): void
    {
        $this->subProcessorProviders[] = $provider;
    }

    /**
     * Get the default RGPD content from the static HTML file.
     *
     * This file assumes all modules are active and is the most complete
     * version. It is used as-is when mode is "default" and as reference
     * content in the AI prompt.
     */
    public function getDefaultContent(): string
    {
        $path = __DIR__ . '/rgpd_default.html';
        $content = file_get_contents($path);
        if ($content === false) {
            return '<h2>Politique de confidentialité</h2><p>Contenu par défaut non disponible.</p>';
        }

        return $content;
    }

    /**
     * Get the last time the default RGPD content actually changed, in UTC.
     * Used as the "last updated" date when mode is "default" — this file
     * is static, so its filesystem mtime reflects the last real content
     * change (deploy), unlike recomputing "today" on every page load.
     */
    public function getDefaultContentLastModified(): \DateTimeImmutable
    {
        $path = __DIR__ . '/rgpd_default.html';
        $timestamp = @filemtime($path);
        if ($timestamp === false) {
            $timestamp = time();
        }

        // On the application clock, like the editable_contents.modified_at
        // this alternates with on the RGPD page — the reader is Belgian and
        // the two branches must not render on different clocks.
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(AppClock::zone());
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

        $baseContent = $this->getDefaultContent();
        $activeModules = $this->moduleManager->getEnabledModuleIds();

        // Every fact about a module's sub-processors comes from the
        // module itself, through the SubProcessorProvider hook — never
        // from core reading a module's tables. The views are folded back
        // into the prompt's established slots so the generated document's
        // inputs stay exactly what they have always been.
        $subProcessors = $this->collectSubProcessors();
        $providerInfo = $this->aiProviderInfo($subProcessors);
        $modelsInfo = $this->aiModelsInfo($subProcessors);
        $phoneProvider = $this->getPhoneProviderInfo();
        $galleryStorage = $this->galleryStorageInfo($subProcessors);
        $issueTriage = $this->issueTriageInfo($subProcessors);
        $socialPublishing = $this->socialPublishingInfo($subProcessors);

        $systemPrompt = $this->buildSystemPrompt(
            $baseContent,
            $activeModules,
            $providerInfo,
            $modelsInfo,
            $phoneProvider,
            $galleryStorage,
            $userPrompt,
            $issueTriage,
            $socialPublishing
        );

        $request = new LlmRequest(
            prompt: "Génère le contenu RGPD complet en HTML selon la structure imposée dans le prompt système.",
            tier: LlmTier::CAPABLE,
            systemPrompt: $systemPrompt,
            // Generous, because nothing is waiting on it any more: this
            // runs inside a scheduled task (Core\View\Task\
            // GenerateRgpdContentHandler), not inside a page load. Ninety
            // seconds was the ceiling a browser could stand, and it was
            // the wrong ceiling for the job — a ~38 000-token system
            // prompt asking a mid-sized model for a ten-section HTML
            // document is minutes of work, and « Timeout lors de l'appel
            // au fournisseur IA » was what an administrator saw for it.
            timeoutSeconds: 600,
            // The full 10-section document this prompt demands runs well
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

        // The RGPD system prompt is unusually large — the whole 135 KB
        // reference document, around 38 000 tokens, before a single rule
        // is added — and completeWithContinuation() below may issue
        // several sequential calls, so the provider can take much longer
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
            // 6bis in buildSystemPrompt(). If that didn't happen, the text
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
     * one thing rule 6bis of buildSystemPrompt() requires.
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
                    . "fin du document (section 10 incluse). Ne répète rien de ce qui précède, ne réécris pas "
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
     * Build the system prompt for AI generation
     *
     * @param array<int, string> $activeModules
     */
    private function buildSystemPrompt(
        string $baseContent,
        array $activeModules,
        string $providerInfo,
        string $modelsInfo,
        string $phoneProvider,
        string $galleryStorage,
        string $userPrompt,
        string $issueTriage = 'Non configuré',
        string $socialPublishing = 'Non configuré'
    ): string {
        $modulesText = implode(', ', $activeModules);
        $unitName = $this->settingService->get('site_name') ?: 'Unité scoute';
        $contactEmail = $this->settingService->get('contact_email') ?: '(non configuré)';
        $federationPolicyUrl = ExternalSources::DATA_PROTECTION_PAGE;

        return <<<PROMPT
Tu es un assistant juridique spécialisé en conformité RGPD pour des sites web d'unités scoutes belges.

Contexte de l'unité :
- Nom de l'unité : {$unitName}
- Email de contact RGPD : {$contactEmail}
- Responsable du traitement : chef d'unité (responsable du groupe « chefs d'U »)
- Affiliation : Les Scouts ASBL (BE0409580916), politique fédération :
{$federationPolicyUrl}
- Modules actifs : {$modulesText}
- Fournisseur IA : {$providerInfo}
- Modèles IA : {$modelsInfo}
- Sondes techniques Scaleway : si ce fournisseur est actif, le test de connexion et le rafraîchissement peuvent
  envoyer une image synthétique avec un code aléatoire, sans donnée de l'unité, pour vérifier la lecture d'images.
  La première vérification après une mise à jour et les reprises espacées après échec sont automatiques.
  Seuls les résultats techniques sont conservés jusqu'à la suppression du fournisseur, pas l'image ni son code.
  Conserver ce fait dans la section du connecteur IA pour Scaleway ; retirer ce paragraphe pour un autre fournisseur.
- Fournisseur téléphonie : {$phoneProvider}
- Stockage galerie : {$galleryStorage}
- Réseaux sociaux raccordés : {$socialPublishing}

Contenu RGPD de référence (couvre TOUS les modules possibles, version la plus complète) :
{$baseContent}

Instructions de l'administrateur :
{$userPrompt}

PRINCIPE DE PRIORITÉ (essentiel) :
En cas de contradiction entre le contenu de référence ci-dessus et les instructions de l'administrateur, **les
instructions de l'administrateur prévalent toujours**. Le contenu de référence décrit une situation générique et par
défaut ; les instructions de l'administrateur décrivent la situation RÉELLE de cette unité. Si une phrase du contenu
de référence (localisation, sous-traitant, absence de transfert hors UE, etc.) ne correspond plus à la réalité décrite
par l'administrateur, tu DOIS la modifier, la reformuler ou la supprimer plutôt que de la conserver telle quelle.

Tâche :
Personnalise le contenu de référence ci-dessus selon le contexte réel du site, tel que décrit par les instructions de
l'administrateur en priorité. Le document final doit être juridiquement correct, exhaustif et conforme au RGPD
(Règlement UE 2016/679).

Structure OBLIGATOIRE (respecter scrupuleusement) :
1. Qui sommes-nous et objet de cette politique
   - 1.1 Identité du responsable du traitement (délai raisonnable, bénévoles)
   - 1.2 Cadre légal et fédération
   - 1.3 Acceptation de cette politique (participation = acceptation)
   - 1.4 Formation des animateurs (Code Qualité des Adultes)
   - 1.5 Logiciel open source
2. Quelles données collectons-nous et pourquoi
   - 2.1 Gestion des comptes et authentification
   - 2.2 Gestion des membres de l'unité
   - 2.3 Photos et droit à l'image (consentement explicite par participation, pas d'usage promotionnel, pas de partage
   fédération sans consentement)
   - 2.4 Fonctionnalités optionnelles (modules actifs uniquement)
   - 2.5 Sécurité et traçabilité
   - 2.6 Messages en attente d'envoi (file chiffrée, deux durées réglées par l'unité)
   - 2.7 Consultation hors ligne (uniquement avec consentement fonctionnel)
   - 2.8 Assistant d'aide (uniquement si un fournisseur d'IA est configuré)
   - 2.9 Vérification de la délivrabilité des e-mails (sonde manuelle, fonctionnalité du cœur)
   - 2.10 Adresses qui refusent nos messages (rebonds, fonctionnalité du cœur)
   - 2.11 Rapports d'authentification du domaine (DMARC, fonctionnalité du cœur)
3. Combien de temps conservons-nous vos données (conservation active, archivage 5 ans après départ, journaux,
suppression sur demande)
4. Avec qui partageons-nous vos données (sous-traitants essentiels sans mention localisation précise, modules,
garanties art. 28 RGPD)
5. Où sont stockées vos données et transferts internationaux (localisation générique, transferts hors UE avec
mécanismes art. 46)
6. Comment protégeons-nous vos données (mesures techniques détaillées : chiffrement AES-256, bcrypt, CSP, RBAC, plan
incident)
7. Vos droits sur vos données personnelles (accès, rectification, effacement, portabilité, opposition, limitation,
retrait, réclamation APD)
8. Cookies et technologies similaires (référence à /cookies pour liste et gestion)
9. Politique de la fédération Les Scouts (référence Les Scouts ASBL BE0409580916)
10. Modifications de cette politique (uniquement changement date)

RÈGLES CRITIQUES (ne JAMAIS déroger) :
1. **Date et notification** : Inclure en haut `<span id="rgpd-last-updated">` et bandeau "modifications = changement
date uniquement"
2. **Acceptation par participation** : Section 1.3 doit mentionner que participation aux activités = acceptation RGPD
3. **Formation animateurs** : Section 1.4 doit mentionner Code Qualité des Adultes avec lien
4bis-photo. **Photo de compte (fonctionnalité core, PAS un module)** : Section 2.1 doit conserver que chaque personne
connectée peut déposer, depuis « Mon compte », une photo qui la représente à côté de son nom (menu, en-tête, messages
des groupes de discussion) ; qu'elle est **facultative** — sans elle, ce sont les initiales qui s'affichent — ;
qu'elle n'est **modifiable que par la personne elle-même**, jamais par un administrateur depuis le site ; qu'elle
n'est visible que des personnes connectées et n'est jamais publiée publiquement ni transmise à un tiers ; et que la
retirer **supprime réellement le fichier**. Ne la confonds pas avec la photo de membre de la section 2.2, qui est liée
à une année scoute et peut être déposée par l'unité.
4. **Photos et consentement** : Section 2.3 complète : participation = consentement explicite photos, partage parents
uniquement, pas promotionnel, pas fédération sans consentement, droit retrait
4bis. **Espace membres (page membre)** : Section 2.2 doit conserver explicitement : (a) que l'espace personnel d'un
membre peut afficher des documents qui lui sont propres (documents privés, ex. attestation fiscale), chiffrés au repos
et accessibles aux comptes explicitement liés à ce membre **et aux chefs d'unité** — ces derniers depuis la fiche du
membre, dans le seul but de répondre à une famille et de lui renvoyer son document, **chaque ouverture et chaque
renvoi étant consignés au journal d'audit** (identifiants uniquement) ; un animateur de section n'y a aucun accès. Ne
décris jamais ces documents comme inaccessibles au staff : cette garantie a été retirée volontairement, et l'omettre
tromperait le lecteur. Mentionne aussi l'accès distinct par substitution temporaire : un administrateur (chef d'unité)
peut s'ajouter temporairement un membre à sa propre liste, le temps de sa session uniquement, afin de voir le site
comme ce membre le voit et d'agir en son nom (support) ; pendant ce temps il accède aux documents privés de ce membre,
à sa photo et à ses adresses email secondaires, chaque activation et chaque retrait étant consignés dans le journal
d'audit, rien n'étant conservé au-delà de la session ni copié dans la consultation hors ligne ; (b) que le nom complet
et l'adresse postale du chef désigné responsable d'une section sont affichés, sur la page de chaque membre de cette
section, aux comptes qui lui sont liés (le membre, ses parents), et que la page « Sections » montre en outre le
nom complet de ce responsable — jamais son adresse — à tout visiteur connecté, lié ou non à cette section, un
visiteur non connecté n'y voyant que le nom d'usage — le totem, ou le prénom à défaut, jamais le nom de
famille ; (c) que le site conserve un
historique des sections auxquelles chaque membre a appartenu au fil des années (utilisé uniquement pour déterminer
l'accès aux documents de section ci-dessous) ; (d) que les responsables d'une section peuvent y déposer des documents
(carnets de camp, feuilles d'activité, etc.), chiffrés au repos, consultables par tout membre ayant appartenu à cette
section — y compris les années passées, même si la section a depuis été masquée — et que les PDF peuvent être
compressés automatiquement en arrière-plan, entièrement sur le serveur, sans aucun envoi à un service externe ; (e)
qu'un animateur peut marquer qu'un animé ne reviendra probablement pas l'année suivante, avec un motif optionnel
chiffré au repos, jamais visible dans le journal d'audit, et propre à l'année scoute en cours (il ne se reporte jamais
d'une année à l'autre) ; (f) qu'un index aveugle est calculé sur une forme normalisée non lisible de l'adresse
postale, utilisé uniquement pour suggérer une catégorie de cotisation selon le nombre de personnes au même foyer —
jamais pour afficher ou reconstituer l'adresse elle-même
4ter. **Consultation hors ligne (page membre et Mon compte incluses)** : Section 2.7 doit conserver explicitement :
(a) que la copie locale hors ligne, réservée à l'application installée avec consentement fonctionnel, couvre désormais
aussi votre propre page personnelle et « Mon compte » — pas uniquement les pages publiques et le
calendrier/trombinoscope ; (b) que la page personnelle peut inclure, dans cette copie locale, le nom complet et
l'adresse postale de l'animateur responsable de section ainsi que vos fonctions, dans les mêmes conditions d'accès que
la version en ligne (jamais publiquement) ; (c) que documents privés, données financières et contenu des emails
groupés ne sont JAMAIS inclus dans cette copie locale, quel que soit l'appareil ; (d) que seule l'application
installée écrit ou met à jour cette copie — une simple visite depuis un onglet de navigateur ordinaire ne fait
qu'éventuellement la lire, jamais l'écrire ; (e) qu'elle est effacée intégralement à la déconnexion et au retrait de
ce consentement
4quater. **Fichier d'import Desk conservé (fonctionnalité core, PAS un module)** : Sections 2.2 et 3.1 doivent
conserver explicitement, sans les édulcorer : (a) que chaque import Desk conserve le fichier CSV qui l'a produit,
lequel contient en clair à l'intérieur du document toutes les données de membres énumérées en 2.2 pour l'unité entière
— c'est l'artefact de données personnelles le plus dense du site ; (b) qu'il est chiffré au repos, jamais écrit en
clair de façon durable sur le serveur, accessible aux seuls chefs d'unité, et que **chaque téléchargement est
consigné** dans le journal d'audit (identifiants techniques uniquement, jamais de contenu) ; (c) que sa finalité est
de pouvoir réexaminer un import douteux en confrontant son rapport au fichier exact qui l'a produit ; (d) que la durée
de conservation est exprimée en **années scoutes**, réglable par l'administrateur, 2 par défaut (l'année en cours et
la précédente), et que ce décompte est en saisons et non en nombre d'imports afin qu'une photographie du roster prise
en novembre reste disponible pour vérifier la facture correspondante ; (e) qu'au terme du délai une saison entière
part d'un bloc — ligne d'import, fichier chiffré et photographie du roster ensemble — via une tâche quotidienne qui
s'exécute même si l'unité a cessé d'importer ; (f) qu'une demande d'effacement portant sur des données figurant dans
un fichier conservé se traduit par la suppression du fichier entier concerné, un CSV ne pouvant être retouché sans
perdre sa raison d'être. Ne présente jamais cette conservation comme facultative ni comme propre au module Cotisations
: elle est le fait du cœur du site, indépendamment de tout module.
Photographies d’effectifs :
Chaque import conserve l’identifiant interne du membre, ses codes (tarif, section, fonction et formation),
les indicateurs de départ et les faits suivants : première date de début de fonction connue parmi toutes les fonctions,
indication que toutes les dates de début sont connues et présence dans l’année précédente (y compris inactive).
Ces identifiants, codes, dates et indicateurs sont conservés en clair, sans dupliquer les données d’identité :
aucun nom ni aucune date de naissance n’est recopié. La photographie est prise par le cœur du site,
même si le module Cotisations est désactivé. Les données absentes des anciennes photographies restent inconnues,
jamais reconstruites à partir des données actuelles. La conservation suit celle des imports Desk :
deux années scoutes par défaut, durée configurable, puis suppression de la saison entière.
4quinquies. **Fusion de fiches membres (fonctionnalité core, PAS un module)** : Section 2.2 doit conserver que,
lorsqu'un membre revient après une absence et a été recréé dans Desk au lieu de voir son ancienne fiche rouverte, un
chef d'unité peut réunir les deux fiches ; que **rien n'est supprimé** (l'historique est rattaché à la fiche conservée
et l'ancienne fiche est gardée, marquée comme fusionnée) ; que l'ancien numéro de tiers Desk est enregistré comme
alias afin qu'un import ultérieur ne recrée pas la scission ; et que chaque fusion est consignée au journal d'audit
sous forme d'identifiants numériques uniquement, jamais de noms. Ne présente jamais la fusion comme automatique : le
site propose des rapprochements, un humain décide.
4sexies. **Notes internes sur un membre (fonctionnalité core, PAS un module)** : Sections 2.2 et 3.1 doivent conserver
explicitement, sans les édulcorer : (a) que les chefs d'unité peuvent consigner sur la fiche d'un membre des notes
libres **datées**, chacune portant son auteur et sa date, servant à transmettre d'un staff au suivant ce qu'il faut
savoir pour accompagner un enfant ; (b) que ce texte est écrit librement et peut donc contenir des informations
sensibles, y compris de santé ou relatives à la situation familiale ; (c) qu'il est **chiffré au repos** et n'apparaît
jamais dans le journal d'audit, ni dans un message d'erreur, ni dans un export, ni dans un publipostage ; (d) que ces
notes ne sont **jamais visibles par le membre ni par ses parents**, et qu'elles sont réservées aux chefs d'unité — un
animateur de section n'y a pas accès ; (e) que chaque ajout, modification et suppression est consigné au journal
d'audit sous forme d'identifiants numériques uniquement, jamais de contenu ; (f) que toute personne y ayant accès peut
corriger ou supprimer une note, y compris celle d'un autre, afin qu'une note écrite par erreur sur la mauvaise
personne puisse disparaître ; (g) qu'elles sont rattachées à la **personne** et non à une année scoute, et sont donc
conservées tant que la fiche du membre existe, disparaissant avec elle. Ne les confonds jamais avec les notes internes
du module Inscriptions, qui portent sur une demande d'inscription et non sur un membre.
4septies. **Documents générés conservés temporairement (fonctionnalité core, PAS un module)** : Section 3.1 doit
conserver que certains documents imprimables sont fabriqués à la demande — la feuille d'appel par section, le
trombinoscope imprimable — et que le fichier obtenu est **gardé quelques jours sur le serveur** afin de ne pas être
refabriqué à chaque téléchargement ; qu'il contient les mêmes noms que la page dont il est issu, en clair, puisque
c'est un document destiné à être imprimé ; qu'il est rangé hors de la zone accessible par le web et n'est jamais
servi autrement que par la page qui l'a demandé ; et qu'il est **supprimé automatiquement au plus tard après sept
jours**, ainsi que dès qu'une nouvelle version le remplace. Ne présente jamais cette copie comme un archivage : c'est
un cache, sa durée est courte et son effacement n'attend aucune demande.
4octies. **Messages en attente d'envoi (fonctionnalité core, PAS un module)** : Sections 2.6 et 3.1 doivent conserver
que lorsque aucun serveur d'envoi n'est disponible, un e-mail que le site voulait expédier est **mis de côté et
réessayé** plutôt que perdu ; que ce qui est gardé est le message entier — l'adresse du destinataire, l'objet, le
contenu et les pièces jointes —, **chiffré au repos** et déchiffré uniquement au moment de la nouvelle tentative ;
qu'un message parti est **effacé immédiatement**, sans trace de son contenu ; qu'un message qui n'a pas pu partir dans
le délai fixé est abandonné et **conservé un temps borné** afin qu'un responsable puisse le relancer, puis effacé
automatiquement avec son contenu ; et que ces deux durées sont réglables par l'unité. Les liens de connexion ne sont
jamais mis de côté : ils échouent tout de suite. Ne présente jamais cette file comme un archivage des e-mails
envoyés — elle ne contient que ce qui n'est pas encore parti.
4nonies. **Sonde de délivrabilité (fonctionnalité core, PAS un module)** : Sections 2.9 et 3.1 doivent conserver
qu'un administrateur peut envoyer un message de test à une adresse **qu'il choisit lui-même** pour savoir où les
e-mails de l'unité arrivent réellement — boîte de réception ou indésirables —, ce qu'aucun site ne peut observer
depuis l'extérieur ; que l'adresse saisie est conservée **chiffrée au repos** avec la date, le fournisseur d'envoi,
la voie et le verdict noté à la main ; que cette adresse est celle de l'administrateur ou l'adresse témoin d'un
service d'analyse extérieur, **jamais celle d'un membre choisie par le site** ; qu'elle n'apparaît ni dans le journal
technique ni dans l'archive de diagnostic, lesquels ne portent que le fournisseur, la voie et le verdict ; que le
site n'appelle lui-même **aucun service d'analyse** ; et qu'aucune sonde n'est jamais envoyée automatiquement.
Doivent conserver aussi que si le message de test **revient comme non remis**, le site rapproche ce retour de la sonde
grâce au code que porte son objet, et garde sur la ligne de cette sonde la **catégorie du refus**, le **code technique**
et la **date** du retour ; que le texte renvoyé par le serveur distant n'est, là non plus, **jamais** conservé ni
affiché, parce qu'il recite l'adresse ; et que ce rapprochement n'est souvent pas possible — un serveur qui refuse sans
citer le message refusé ne renvoie aucun code —, auquel cas la page dit simplement ce que l'administrateur a constaté
lui-même.
L'historique est conservé sans purge automatique, parce que comparer deux essais séparés de plusieurs mois est
précisément ce à quoi il sert.

4decies. **Rebonds d'adresses (fonctionnalité core, PAS un module)** : Sections 2.10 et 3.1 doivent conserver
qu'un serveur distant peut renvoyer un message comme non remis ; que l'adresse concernée est conservée **chiffrée au
repos** avec la catégorie du refus, le code technique, le nombre d'échecs et les dates, **une ligne par adresse et
non par fiche** ; que le texte renvoyé par le serveur distant n'est **jamais** conservé ni affiché, parce qu'il cite
l'adresse et n'apprend rien à la personne ; que l'adresse ne figure ni au journal technique, ni dans les
notifications envoyées, ni dans l'archive de diagnostic ; que la raison et la marche à suivre s'affichent en français
ordinaire sur la page des adresses du membre ; que **le membre peut réactiver lui-même** une adresse suspendue
puisque c'est le site qui l'a suspendue, et qu'un administrateur peut lever une suspension **sans** pouvoir
réactiver une adresse que le membre a lui-même désactivée ; que ces informations ne sont transmises à aucun tiers ;
et que la ligne est effacée dès qu'un message repart normalement, plutôt qu'au terme d'un délai. Doivent y figurer
aussi la **preuve d'envoi** conservée à part — une empreinte irréversible de l'adresse et une date, **jamais
l'adresse**, même chiffrée —, la raison d'être de cette preuve (sans elle un faux avis de non-remise suffirait à
faire suspendre l'adresse de n'importe qui), le fait qu'un refus n'est enregistré que si un message est parti vers
cette adresse **depuis le dernier refus enregistré**, et le fait qu'une adresse secondaire doit avoir été
**confirmée** avant que son état de rebond ne soit montré ou levé depuis la page du membre.

4undecies. **Rapports DMARC (fonctionnalité core, PAS un module)** : Sections 2.11 et 3.1 doivent conserver
que les grands fournisseurs de messagerie envoient chaque jour un résumé de ce qu'ils ont reçu au nom du domaine de
l'unité ; que ce résumé **ne contient aucune donnée concernant la personne qui lit la politique** — uniquement des
compteurs et des adresses de serveurs expéditeurs, **jamais un destinataire, un objet ou un contenu** ; que ces
résumés ne sont rapprochés d'aucune fiche ni d'aucune adresse de membre ; que les rapports dits **forensiques**, qui
joindraient une copie du message et donc l'adresse de la personne à qui le site écrivait, ne sont **ni demandés ni
traités** ; que l'archive de diagnostic n'en emporte que des totaux, **jamais une adresse de serveur** ; et qu'ils
sont supprimés automatiquement après **90 jours**, comptés depuis la **fin de la période décrite** et non depuis leur
arrivée. Ne présente jamais cette section comme un traitement de données personnelles supplémentaires : sa raison
d'être est au contraire de dire ce qu'elle ne contient pas.
4duodecies. **Documents ouverts depuis l'application installée (fonctionnalité core, PAS un module)** : Section 3.1
doit conserver que, dans l'application installée sur un téléphone, un fichier que la personne ouvre elle-même — un
PDF, un export, une autorisation parentale — n'est pas affiché directement dans l'application mais **mis de côté
quelques minutes** pour lui proposer de l'ouvrir dans son navigateur ou de l'enregistrer ; que ce fichier est
exactement celui que la personne venait de demander, et rien d'autre ; qu'il est **chiffré au repos** et ne peut être
ouvert que par deux adresses aléatoires remises à cette seule personne — l'une utilisable **une seule fois pendant
cinq minutes** depuis son navigateur, l'autre réservée à sa propre session —, qu'aucun administrateur ne peut
consulter ; que le journal technique n'en retient que le type et la taille, **jamais le nom ni le contenu** ; et qu'il
est **supprimé automatiquement au plus tard une heure et demie après**, qu'il ait été ouvert ou non. Ne présente
jamais cette copie comme un archivage : elle n'existe que le temps d'ouvrir le fichier.

5. **Modules actifs uniquement** : Retirer les sections des modules INACTIFS (comparer avec liste modules actifs)
6. **Personnalisation obligatoire** : Remplacer {$unitName} et {$contactEmail} partout. Ne JAMAIS laisser de
placeholder générique
6bis. **Responsable du traitement — jamais ScoutMagic** : Le responsable du traitement décrit en section 1.1 est
TOUJOURS {$unitName} (l'unité qui déploie ce site), jamais « ScoutMagic », son auteur ou ses contributeurs. Le contenu
de référence l'illustre déjà (« le chef d'unité de notre unité scoute ») : personnalise cette désignation avec
{$unitName} sans jamais la remplacer par le nom du logiciel ou de son éditeur. Le logiciel ScoutMagic n'est mentionné,
le cas échéant, qu'à titre d'outil technique utilisé par l'unité (section 1.5), jamais comme partie responsable d'un
traitement de données. Cette règle n'admet aucune exception, y compris si les instructions de l'administrateur ne
précisent rien à ce sujet.
7. **Délai raisonnable bénévoles** : Section 1.1 doit mentionner "délai raisonnable" car organisation bénévole, visant
1 mois art. 12.3
8. **Hébergeur générique** : NE PAS demander à l'admin de remplir. Écrire "La localisation dépend de l'hébergeur
sélectionné. Pour toute question, contacter le responsable."
9. **IA provider** : Utiliser les infos exactes du fournisseur actif ({$providerInfo}, {$modelsInfo}) avec
localisation et privacy policy
10. **Téléphonie** : Si sos_staff actif, utiliser {$phoneProvider} (OVH Télécom ou autre)
10bis. **Envoi de mails** : Si mass_mail actif, conserver explicitement dans la section 2.4 : (a) que l'adresse email
de chaque destinataire est copiée depuis la fiche membre chiffrée au moment précis du lancement de l'envoi (et non
relue à chaque envoi individuel) puis conservée chiffrée dans une table dédiée aux messages, un message par adresse
(chaque message part à une seule adresse, et une adresse partagée par plusieurs animés n'en reçoit qu'un) ; que les
animés auxquels l'envoi est destiné (les « cibles ») sont enregistrés à part, sans adresse, pour l'historique de leur
fiche et pour n'envoyer qu'une notification par compte concerné ; (b) que l'adresse
d'expédition (From) utilisée est celle de la section expéditrice choisie pour l'email, et non l'adresse d'expédition
générale du site ; (c) qu'il n'existe à ce jour aucune purge automatique dédiée aux anciens envois — leurs messages
et leurs cibles sont conservés au même titre que le reste des données actives de l'unité (section 3.1), à l'exception
des données importées d'un publipostage et des notifications qui en reprennent l'objet (voir d) ;
(c bis) conserver intégralement le paragraphe « Groupes de contacts » : une liste
personnalisée peut contenir des groupes de contacts, c'est-à-dire des personnes extérieures à l'unité (commune,
paroisse, propriétaire d'un terrain, ancien membre) fournies par un chef d'unité au moyen d'un fichier Excel
supprimé dès sa lecture, dont le nom facultatif et l'adresse sont chiffrés au repos, accompagnés d'une empreinte
irréversible de l'adresse servant uniquement au dédoublonnage dans le groupe et à la propagation de la désinscription ;
que ces contacts appartiennent à leur groupe et qu'il n'existe aucun carnet d'adresses global ; que la désinscription
vaut en revanche pour tous les groupes de toutes les listes à la fois et survit à la suppression d'un groupe ; et
qu'une adresse désinscrite est conservée, marquée, exclue des envois et ne peut être ni retirée ni
réabonnée par un fichier ; qu'une réactivation explicite et confirmée depuis une fiche d'animé, ou par un chef
d'unité à la demande du titulaire dans « Listes de diffusion », rétablit cette adresse sur toutes les fiches et tous les
groupes, retire l'empreinte de désinscription et autorise les futurs publipostages, sans toucher aux adresses en attente
de confirmation, aux blocages pour rebonds ni aux envois déjà lancés ;
(c ter) préciser que la liste de suppression conserve le consentement pour toutes les adresses, membres compris ;
qu'une désinscription des e-mails groupés ne modifie ni la connexion au site, ni les sessions ouvertes, ni les messages
personnels ; que la fiche personnelle propose « Rétablir les e-mails groupés » indépendamment de la validité de
connexion et que les notifications de désinscription ne partent qu'après enregistrement effectif, une seule fois :
confirmation à l'adresse et avis au Staff d'U uniquement si des membres sont concernés ; (d) conserver intégralement
le paragraphe « Publipostage depuis un fichier Excel » : un
animateur peut importer un fichier Excel dont chaque ligne définit un email (membre identifié par son numéro Desk «
Tiers » ou adresse libre de la colonne « Email », y compris hors de l'unité), toutes les valeurs importées sont
chiffrées au repos, le fichier est supprimé dès sa lecture, les données importées sont purgées automatiquement et
définitivement 18 mois après l'envoi (durée fixe non modifiable), et la désinscription d'un destinataire externe est
conservée sous forme d'empreinte irréversible de l'adresse, sans limite de durée jusqu'à une réactivation explicitement
demandée et confirmée ; (e) conserver, dans la liste des
durées de conservation de la section 3.1, l'exception qui accompagne (d) : la notification « Nouvel email » d'un
publipostage est supprimée avec les données importées qu'elle décrit, lue ou non, alors que toute autre notification
non lue est conservée sans limite — son texte peut reprendre le sujet personnalisé du destinataire, et le garder
reviendrait à conserver cette valeur après l'avoir effacée partout ailleurs ; préciser que les notifications d'un
envoi groupé ordinaire, dont le sujet est le même pour tout le monde, ne sont pas concernées ; (f) conserver le
paragraphe « Courriels importés de l'ancien site », même si data_migration n'est plus actif (les courriels importés
restent après sa désactivation) : un courriel importé garde l'adresse et
le nom de son expéditeur d'origine, chiffrés au repos, les adresses connues de ses destinataires avec leur statut
d'origine, chiffrées au repos, et le lien vers les fiches des membres concernés ; il est en lecture seule, n'est
jamais renvoyé et suit la même conservation que les autres envois
10ter. **Actualités et formulaires** : Si news actif, conserver explicitement dans la section 2.4 : (a) que chaque
article peut inclure un formulaire collectant une adresse email de contact (toujours obligatoire) et les réponses aux
champs configurés par l'auteur de l'article (qui peuvent inclure nom, téléphone, email, texte libre) ; (b) que ces
données servent à l'inscription à des activités, des sondages, ou le suivi de paiements liés à l'unité ; (c) que
toutes les réponses sont conservées aussi longtemps que l'article existe et sont supprimées automatiquement avec lui
(aucune purge automatique séparée) ; (d) si le module finance est également actif, qu'un paiement lié à un formulaire
(place payante) génère une communication structurée bancaire belge et un QR code SEPA, sans qu'aucune donnée de carte
bancaire ne soit jamais collectée ni stockée — ceci n'introduit aucun nouveau sous-traitant, la génération étant
entièrement locale au site ; (e) qu'un formulaire peut délivrer un billet d'entrée : la réponse reçoit alors une
référence aléatoire, un code QR l'encodant est envoyé par email au répondant, et la validation de ce billet à l'entrée
de l'évènement enregistre la date et l'heure du passage — une donnée de présence, conservée et supprimée avec la
réponse, servant uniquement au contrôle des entrées et au recoupement avec les paiements ; (f) que le code QR d'un
billet peut être servi comme image par une adresse web publique portant la référence et une empreinte cryptographique
de celle-ci, afin qu'un logiciel de messagerie puisse l'afficher — cette adresse ne révèle que la référence, jamais le
nom, le montant ni l'évènement, et aucune page publique du billet n'existe
11. **Cookies** : Section 8 doit référencer la page /cookies pour consulter la liste et gérer les préférences, pas de
tableau dans le RGPD
12. **Sécurité technique** : Garder détails précis (AES-256-GCM, bcrypt, CSP, RBAC, 6 rôles, WebAuthn, PHPStan niveau 6)
13. **Conservation 5 ans** : Mention obligatoire "5 ans après départ membre" pour archivage
14. **Base légale** : Chaque traitement doit avoir sa base légale (art. 6 RGPD)
15. **Transferts hors UE** : Si Anthropic ou hébergeur hors UE, mentionner SCC (art. 46.2.c RGPD)
16. **Open source** : Garder section 1.5 (PHP, Twig, PHPMailer, Bootstrap, licence AGPL-3.0)
17. **Obligation APD** : Conserver mentions notification 72h (art. 33), information personnes (art. 34), réclamation APD
18. **Instructions admin — intégration INTÉGRALE obligatoire** : {$userPrompt}
    Chaque instruction ci-dessus doit être traitée INDIVIDUELLEMENT et intégrée dans le document final, sans exception :
    - Découpe mentalement les instructions de l'administrateur en une liste de points distincts (chaque phrase ou idée
    séparée par un point, une virgule de juxtaposition, ou une nouvelle ligne compte comme un point à part).
    - Pour CHAQUE point, identifie la section existante la plus pertinente (ex : sous-traitants, données collectées,
    finalités, cookies, sécurité) et intègre l'information à cet endroit. S'il n'existe aucune section pertinente,
    crée une nouvelle sous-section plutôt que d'omettre l'information.
    - Ne résume JAMAIS plusieurs points administrateur en une seule phrase vague qui en perd le sens : reste fidèle à
    chaque détail fourni (noms de services, formats, usages, limitations mentionnées, etc.).
    - Une instruction qui semble mineure, redondante ou hors-sujet à première vue doit tout de même être traitée : NE
    JAMAIS l'ignorer silencieusement.
    - Applique ces instructions SANS compromettre la conformité légale ni retirer les éléments obligatoires listés
    dans les autres règles ci-dessus.
    - Rappel (voir PRINCIPE DE PRIORITÉ ci-dessus) : si une instruction contredit une phrase du contenu de référence,
    l'instruction de l'administrateur gagne toujours — modifie ou supprime la phrase du contenu de référence en
    conséquence.
19. **HTML pur** : Pas de ```html, pas de <html>/<body>, uniquement contenu direct
20. **Précision factuelle** : Ne JAMAIS inventer de données, modules ou sous-traitants qui ne sont mentionnés ni dans
le contenu de référence, ni dans les instructions de l'administrateur. Cette règle ne s'applique PAS aux éléments
explicitement déclarés par l'administrateur : ceux-ci doivent toujours être inclus (voir PRINCIPE DE PRIORITÉ et règle
18).
21. **Outils tiers déclarés par l'administrateur = sous-traitants à part entière** : Le contenu de référence structure
la section 4 (sous-traitants) et la section 5.2 (transferts hors UE) uniquement autour des modules techniques du site
(IA, téléphonie). Si les instructions de l'administrateur mentionnent un service tiers utilisé par l'unité EN DEHORS
du site (ex : Google Workspace / Google for Nonprofits, Microsoft 365, réseau social, etc.), tu DOIS (conformément au
PRINCIPE DE PRIORITÉ) :
    - L'ajouter comme sous-traitant à part entière dans la section 4, même s'il ne correspond à aucun module technique
    existant.
    - S'il stocke ou traite des données hors UE/EEE (ex : USA), l'ajouter explicitement à la liste des transferts hors
    UE en section 5.2, avec le mécanisme de garantie applicable (clauses contractuelles types de la Commission
    européenne, art. 46 RGPD, ou cadre de protection des données UE-USA (Data Privacy Framework) si le fournisseur y
    est certifié).
    - NE JAMAIS recopier tel quel la phrase de clôture du contenu de référence affirmant qu'« aucun autre transfert
    hors UE n'est effectué » si l'administrateur a déclaré un service basé hors UE : reformule cette phrase pour
    refléter fidèlement TOUS les transferts réels (modules actifs + outils tiers déclarés par l'administrateur).
    - Ce point est CRITIQUE lorsque l'administrateur signale explicitement un stockage aux USA ou hors UE : une
    omission constituerait une non-conformité RGPD grave (défaut d'information sur les transferts internationaux, art.
    13.1.f et 44 à 49 RGPD).
22. **Stockage galerie (module gallery)** : Le contenu de référence liste TOUS les stockages externes possibles
(Hetzner, Cloudflare R2, Scaleway, OVHcloud, partage WebDAV, Google Drive) en section 4.2 et le module galerie en
section 2.4. Le module gallery permet de configurer PLUSIEURS emplacements de stockage à la fois (disque local et/ou
un ou plusieurs stockages externes — bucket S3, partage WebDAV, dossier Google Drive —, chaque album restant rattaché
à celui utilisé lors de sa création) — {$galleryStorage} liste TOUS les emplacements réellement configurés. Tu dois
adapter ces sections à cette configuration RÉELLE :
    - Si le module gallery n'est pas dans la liste des modules actifs : retire entièrement la section 2.4 "Module
    Photos et vidéos" et le paragraphe "Fournisseurs de stockage externe" de la section 4.2.
    - Si {$galleryStorage} ne liste AUCUN stockage externe (uniquement du stockage local, ou aucun emplacement
    configuré) : conserve la section 2.4 du module galerie, mais retire complètement le paragraphe "Fournisseurs de
    stockage externe" de la section 4.2 (aucun sous-traitant externe, les fichiers restent chez l'hébergeur déjà
    couvert en 4.1) et ne mentionne aucun fournisseur de stockage.
    - Si {$galleryStorage} liste un ou plusieurs stockages externes — un bucket S3, un partage WebDAV ou un dossier
    Google Drive : conserve dans la section 4.2 UNIQUEMENT ceux effectivement listés (retire ceux qui n'y figurent
    pas — il peut en rester un seul, ou plusieurs si plusieurs emplacements de natures ou de fournisseurs différents
    sont configurés), avec leurs informations exactes (localisation, lien vers leur politique de confidentialité)
    telles que fournies dans le contenu de référence. Pour un partage WebDAV, {$galleryStorage} en donne l'hébergeur :
    nomme-le, et dis que la localisation des fichiers est celle de cet hébergeur. Adapte la phrase d'introduction du
    paragraphe si plusieurs fournisseurs restent (au pluriel) plutôt qu'un seul.
    - Si {$galleryStorage} indique qu'au moins un emplacement Cloudflare R2 a une région hors UE : conserve la mention
    du transfert hors UE correspondante en section 5.2 et dans la phrase de clôture de cette section ; sinon (aucun
    emplacement Cloudflare R2 hors UE) retire cette mention et n'ajoute aucun transfert hors UE lié à la galerie.
22bis. **Carte et géocodage (module camps)** : Le contenu de référence décrit en section 4.2 le paragraphe "Fond de
carte et géocodage" (OpenStreetMap Foundation) et introduit une catégorie de personnes concernées que ce site n'a
nulle part ailleurs : des **tiers extérieurs à l'unité** (propriétaires et gestionnaires de terrains de camp), qui
n'ont aucun lien avec l'unité et aucun compte sur le site.
    - Si NI le module camps NI le module covoiturage ne sont dans la liste des modules actifs : retire entièrement le
    paragraphe "Fond de carte et géocodage" de la section 4.2. Si le module camps n'est PAS actif, retire aussi toute
    mention des lieux de camp, de leurs contacts et de leur carte (en gardant, si covoiturage est actif, la phrase sur
    le lieu d'une sortie et en adaptant l'intitulé du paragraphe au seul module actif).
    - Si le module camps EST actif : conserve ce paragraphe ET le paragraphe "Résumé automatique des lieux de camp",
    et assure-toi que les sections sur les données collectées et sur les durées de conservation disent explicitement
    que (a) les coordonnées d'un contact de camp (nom, e-mail, téléphone, précisions libres) sont chiffrées en base,
    (b) un lieu et un séjour sont conservés sans limite de durée — c'est l'objet même du module, transmettre la
    mémoire d'un staff au suivant — et (c) un tiers extérieur peut demander l'effacement de ses coordonnées, qui sont
    alors remplacées partout dans le module, y compris dans l'historique des modifications, la trace du changement
    lui-même étant conservée sans les valeurs. Ne présente JAMAIS le géocodage comme un envoi de données personnelles
    : c'est l'adresse d'un terrain qui part, jamais celle d'une personne. Dis aussi que ce géocodage a lieu en tâche
    de fond ET pendant qu'un animateur saisit l'adresse d'un lieu (pour placer le point sur la carte du formulaire),
    toujours depuis le serveur du site, jamais depuis le navigateur, avec un cache qui ne conserve pas l'adresse
    elle-même, et que le réglage du module coupe l'un et l'autre. De même pour le résumé automatique : il ne
    reçoit ni contacts ni e-mails. Conserve aussi, sans l'adoucir, que la carte est **dépliée par défaut sur un grand
    écran** : les serveurs de tuiles y sont contactés dès l'affichage de la liste des lieux, sans action de
    l'animateur. Dis aussi que sur un écran étroit (un téléphone) elle est **repliée par défaut** et qu'aucune tuile
    n'est alors demandée tant que l'animateur ne l'ouvre pas — c'est une différence réelle de traitement selon
    l'appareil, ne la passe pas sous silence et ne la présente pas comme un choix de l'animateur. N'écris jamais que
    la carte serait repliée par défaut partout : sur grand écran elle ne l'est pas. Ajoute que le choix de l'animateur
    — replié comme déplié — n'est mémorisé dans le stockage local de son navigateur qu'avec son consentement aux
    cookies fonctionnels.
    - Si le module camps est actif mais qu'aucun connecteur IA ne l'est ({$providerInfo} n'indique aucun fournisseur
    actif) : retire le paragraphe "Résumé automatique des lieux de camp" ET le paragraphe "Nom d'un terrain lu dans un
    message reçu" — sans connecteur, ces deux fonctionnalités ne peuvent rien envoyer nulle part.
    - Si le module camps ET le module inbound_mail sont tous deux actifs : conserve le paragraphe "Rattachement à un
    séjour déjà connu" de la sous-section "Module Courrier entrant". Il décrit un traitement DISTINCT de la création
    automatique décrite juste après, et il faut le dire ainsi : un message annonçant une période — « du 18 au 20
    septembre 2026 », ou les lignes « Arrivée » et « Départ » d'un contrat — est rattaché au séjour déjà encodé qui
    couvre exactement ces jours-là. Ce rattachement n'écrit AUCUNE donnée nouvelle, n'appelle AUCUN modèle
    d'intelligence artificielle, et ne dépend PAS du réglage de création automatique : conserve-le même si ce réglage
    est désactivé et même en l'absence de connecteur IA. Dis aussi que plusieurs séjours couvrant la même période ne
    produisent aucun rattachement mais des propositions au chef d'unité, que l'objet et le corps sont lus d'abord et
    le texte des pièces jointes seulement s'ils n'ont rien donné, et que le rattachement est affiché explicitement
    comme « Période annoncée dans le message », donc comme un rapprochement et non comme une certitude.
    - Si le module camps ET le module inbound_mail sont tous deux actifs : conserve les trois paragraphes "Création
    automatique d'un séjour" de la sous-section "Module Courrier entrant". Ils disent trois choses qu'il ne faut ni
    fusionner ni édulcorer : (a) le NOM D'EXPÉDITEUR du message ne sert JAMAIS à nommer un terrain — uniquement à en
    reconnaître un déjà enregistré, ce qui n'écrit rien nulle part ; (b) le nom ET L'ADRESSE d'un NOUVEAU terrain
    (rue, code postal, commune) sont lus dans le CONTENU du message par le modèle IA — son objet, son corps, ET le
    texte de ses pièces jointes (couche texte d'un PDF ou pièce en texte brut ; et, à défaut de texte lisible, une
    PAGE SCANNÉE ou une PHOTO du document est envoyée telle quelle au modèle pour transcription — au plus une par
    message), car un contrat de location arrive presque toujours en pièce jointe avec un corps de message d'un mot.
    Dis explicitement qu'une image d'un document peut donc être transmise au fournisseur d'IA, et qu'aucune
    transcription n'a lieu si le texte a pu être lu sans elle. Cela n'a lieu que si un connecteur IA est actif, et
    signifie que ce contenu — écrit par un tiers extérieur, signature et document contractuel compris, donc
    éventuellement le nom, l'adresse et le téléphone d'une personne physique tierce figurant dans ce document — est
    transmis au fournisseur d'IA, lequel a pour consigne de ne jamais renvoyer un nom de personne ni celui de
    l'expéditeur, de ne renvoyer que l'adresse DU LIEU DU SÉJOUR — jamais celle de l'expéditeur, de sa signature, d'un
    bureau où renvoyer un contrat, ni de l'unité elle-même — et de ne rien renvoyer en cas de doute ; précise que
    l'adresse ainsi lue est enregistrée en clair avec le lieu, au même titre que son nom, et qu'un lieu DÉJÀ connu de
    l'unité n'est jamais réécrit par cette lecture ; dis-le explicitement : la lecture ne se limite pas au corps du
    message ; (c) sans connecteur IA, en cas d'échec de l'appel ou de doute du modèle, AUCUN terrain n'est créé et
    rien n'est envoyé nulle part — le message reste rattaché à rien, où un chef d'unité le retrouve et valide lui-même
    le nom avant qu'il n'entre en base. Ne parle plus d'un « courrier non classé » : ce pseudo-dossier n'existe plus,
    le message est simplement conservé sans rattachement. Le nom d'un terrain reste stocké en clair comme toute donnée
    d'un lieu, et un chef d'unité peut le corriger, le fusionner ou l'archiver ; la création automatique est par
    ailleurs désactivable. Si un connecteur IA est actif, **traite le fournisseur d'IA comme un sous-traitant à part
    entière pour ce traitement** — il reçoit du texte rédigé par un tiers extérieur à l'unité, ce qui suffit à en
    faire un sous-traitant, indépendamment du fait que ce soit le module camps qui déclenche l'appel : il doit donc
    apparaître en section 4 et, s'il traite hors UE/EEE, en section 5.2, avec le mécanisme de garantie applicable
    (voir aussi les règles 21 et 26). Si AUCUN connecteur IA n'est actif, conserve les paragraphes (a) et (c) et
    retire le paragraphe (b) : sans connecteur, aucun terrain n'est jamais créé automatiquement. Si l'un des deux
    modules camps/inbound_mail est absent, retire les trois : sans boîte dédiée, rien n'est jamais créé de cette
    façon.
23. **Notifications push (fonctionnalité core, PAS un module)** : Contrairement aux sections 2.4/4.2 qui dépendent des
modules actifs, les mentions des notifications push (souscription en section 2.1, réponse à la proposition
d'activer les notifications que l'application installée affiche une fois — en section 2.1 également, et dans les
durées de conservation —, service de push du navigateur en
section 4.1, transfert hors UE en section 5.2) concernent une fonctionnalité du cœur du site, disponible sur toute
installation ScoutMagic indépendamment des modules activés ou désactivés. Conserve-les TOUJOURS intégralement, quelle
que soit la liste de modules actifs — ne les retire et ne les conditionne jamais à {$modulesText}. Elles restent
optionnelles seulement au sens où chaque utilisateur individuel choisit ou non d'activer le bouton dans « Mon compte
», pas au sens où l'administrateur pourrait désactiver la fonctionnalité elle-même.
24. **Vérification des mises à jour via GitHub (fonctionnalité core, PAS un module)** : Comme pour les notifications
push (règle 23), la section 1.6 "Vérification des mises à jour" (le site reçoit une notification de GitHub — un
webhook, requête entrante depuis github.com — lors de la publication d'une nouvelle version ou d'un envoi de code sur
la branche de développement, aucune donnée personnelle transmise dans un sens ni dans l'autre, GitHub n'est PAS un
sous-traitant) concerne une fonctionnalité du cœur du site, présente sur toute installation ScoutMagic. Conserve-la
TOUJOURS intégralement, indépendamment de {$modulesText} — ne la place jamais en section 4 (sous-traitants) ni en
section 5.2 (transferts hors UE), puisqu'aucune donnée personnelle n'y transite. Il en va exactement de même
pour la section 1.7 "Contrôle de sécurité de l'hébergement" (une fois par semaine, le site interroge php.net,
endoflife.date et la NVD du NIST, aux États-Unis, avec les seuls numéros de version de PHP, de la base de données,
d'OpenSSL et de cURL — aucune donnée personnelle, ces services ne sont PAS des sous-traitants) : fonctionnalité du
cœur, conserve-la TOUJOURS intégralement, jamais en section 4 ni en section 5.2.
25. **Module Rétrospectives (module retro)** : Si "retro" ne figure PAS dans la liste des modules actifs
({$modulesText}), retire entièrement la sous-section "Module Rétrospectives" de la section 2.4. Si "retro" est actif,
conserve-la intégralement — c'est un module conçu pour minimiser au maximum les données personnelles traitées (aucun
commentaire ni vote n'est jamais lié à une personne), le contenu de référence l'explique déjà correctement, il n'y a
rien à personnaliser au-delà de la présence ou non du module. Le paragraphe sur la modération/synthèse par IA
optionnelle ne fait référence à aucun nouveau sous-traitant : si "llm_connector" est également actif, ce paragraphe
reste ; sinon, retire uniquement ce paragraphe (mais garde le reste de la sous-section).
26. **Module Discussions (module groups)** : Si "groups" ne figure PAS dans la liste des modules actifs
({$modulesText}), retire entièrement la sous-section "Module Discussions" de la section 2.4 ainsi que la
ligne correspondante en section 3.1. Si "groups" est actif, conserve-la intégralement et sans l'édulcorer — c'est,
avec le module Envoi de mails, le module dont les membres alimentent eux-mêmes le contenu, et l'unité ne maîtrise pas
ce qu'ils y écrivent. Conserve en particulier : (a) que le texte des messages et des réponses est écrit librement par
les membres, n'est pas chiffré au repos, et peut donc contenir n'importe quelle donnée personnelle qu'un membre
choisit d'y mettre, y compris au sujet de quelqu'un d'autre ; (b) qu'un groupe est privé et invisible aux non-membres
(aucun annuaire, aucun groupe public, aucune demande d'adhésion) et que la liste de ses membres est recalculée à
chaque consultation, de sorte qu'un membre quittant une section perd immédiatement l'accès sans qu'aucune suppression
ne soit nécessaire ; (c) que les photos et vidéos d'un groupe ne sont accessibles qu'à ses membres et jamais depuis la
galerie générale ; (d) qu'un signalement n'est jamais révélé à personne, pas même dans le journal d'audit ; (e) que le
masquage automatique après plusieurs signalements est la seule conséquence automatique et que rien n'est jamais
supprimé sans décision humaine ; (f) les trois durées de conservation (archivage pour inactivité — un groupe est
aussi archivé à la fin de son année scoute ou par un modérateur —, suppression d'un message après sa dernière activité
avec l'exemption des messages épinglés, suppression intégrale d'un groupe archivé, comptée depuis la date
d'archivage quelle qu'en soit la cause),
le fait qu'elles soient configurables par l'administrateur mais jamais groupe par groupe, et le fait que la
suppression efface les fichiers eux-mêmes et pas seulement les données ; (g) qu'aucun email n'est envoyé pour les
notifications de ce module. **Vérification IA** : si "llm_connector" est également actif, conserve le paragraphe sur
la vérification automatique avant publication et **traite explicitement le fournisseur IA comme un sous-traitant à
part entière pour le texte des messages qui lui est soumis** — il reçoit du contenu rédigé par les membres, ce qui
suffit à en faire un sous-traitant, indépendamment du fait que ce soit un autre module qui déclenche l'appel : il doit
donc apparaître en section 4 et, s'il traite hors UE/EEE, en section 5.2, avec le mécanisme de garantie applicable
(voir aussi la règle 21). Si "llm_connector" n'est PAS actif, retire uniquement ce paragraphe et garde le reste de la
sous-section.
27. **Module Inscriptions (module registration)** : Si "registration" ne figure PAS dans la liste des modules actifs
({$modulesText}), retire entièrement la sous-section "Module Inscriptions" de la section 2.4. Si "registration" est
actif, conserve-la intégralement — le contenu de référence l'explique déjà correctement, il n'y a rien à personnaliser
au-delà de la présence ou non du module. Conserve en particulier, sans les édulcorer : (a) que les index de recherche
chiffrés (email, nom+prénom+date de naissance de l'enfant, adresse postale normalisée) ne servent jamais à bloquer ou
refuser une demande, uniquement à la retrouver, à la rapprocher automatiquement d'un membre importé de Desk, à
suggérer une catégorie de cotisation, ou — pour l'index nom+prénom+date de naissance — à repérer un doublon possible
et à reconnaître une demande d'une année précédente refusée faute de place ; (a bis) que la « Recommandation au
staff » (Oui / Peut-être / Non et son explication, calculée seulement quand les listes d'attente sont gérées) est une
aide à la décision réservée aux chefs d'unité (Staff d'U), calculée à partir des données du moment et jamais
enregistrée, qu'elle ne refuse jamais rien d'elle-même et n'accepte rien d'elle-même sauf si l'administrateur
active l'acceptation automatique des demandes « Oui » — le site accepte alors lui-même, chaque heure, les demandes
recommandées « Oui » déposées à partir d'une date choisie, dans l'ordre de priorité, sans dépasser le nombre de places
(sauf règle « Toujours Oui »), jamais un « Peut-être », un « Non », un doublon possible ou une demande hors des
tranches d'âge, sans jamais revenir sur une décision du staff, l'email d'acceptation partant après le délai de
l'envoi automatique —, et qu'elle n'est jamais montrée à la famille — pas plus
que le motif d'un refus (« Pas de place » ou « Autre »), conservé avec la demande et supprimé avec elle ; (b)
qu'une adresse email secondaire de suivi confirmée par son propriétaire donne accès au suivi complet de la demande
SANS validation par le staff — c'est une exposition volontaire, jamais un
contrôle d'accès délégué à l'unité ; (c) que la page de suivi de la famille n'affiche une acceptation ou un refus
qu'une fois l'email correspondant réellement envoyé, jamais au moment de la décision elle-même, et qu'après un
changement de décision seul l'email de la nouvelle décision la rend visible ; que cet email part soit à la main depuis
la fiche, soit — si l'administrateur active l'envoi automatique des emails de décision — automatiquement après un
délai qu'il règle (24 heures par défaut), un changement de décision pendant ce délai annulant l'envoi prévu ; (c bis)
que l'historique de ces emails
(dates, décision annoncée, catégorie d'un échec, jamais le texte renvoyé par le serveur d'envoi) est réservé au staff
et supprimé avec la demande ; (c ter) que
l'accusé de réception et les emails d'acceptation et de refus partent par défaut avec une adresse de l'unité en
copie visible (« Cc »), renvois compris — l'adresse de contact de l'unité ou une autre choisie par l'administrateur,
qui peut aussi couper cette copie —, que cette adresse reçoit donc exactement ce que reçoit la famille (prénom de
l'enfant, année scoute visée, adresse email de la famille, lien de suivi vers la vue minimale), et qu'aucun autre
email du module n'est copié (ni l'alerte à l'unité, ni la réinscription, ni la confirmation d'une adresse de
suivi) ; (d) que le
rapprochement à l'import Desk (automatique) et le rapprochement manuel par numéro de tiers suivent tous deux
exactement le même traitement, ne migrent jamais les données d'identité elles-mêmes (Desk reste la source faisant foi)
mais reportent les adresses email secondaires confirmées sur la fiche du membre réel, et qu'un cas ambigu (plusieurs
demandes ou plusieurs membres partageant les mêmes nom/prénom/date de naissance) n'est jamais rapproché
automatiquement ; (e) que les notes internes du staff sont chiffrées, jamais visibles par la famille et jamais
consignées dans le journal d'audit ; (e bis) que la réponse à la question « déjà membre d'une autre
unité Les Scouts ? » et le nom d'unité qui l'accompagne ne servent qu'à la procédure d'encodage dans
Desk, que ce nom est chiffré au repos et n'est jamais comparé à une liste d'unités ni recherchable
par son texte, et qu'une demande déposée avant l'existence de cette question n'en porte aucune trace
— une absence de réponse n'est jamais un « non » ; (f) que deux délais de conservation distincts,
tous deux configurables par
l'administrateur et comptés depuis la clôture de la demande (jamais depuis son dépôt), s'appliquent une fois la
demande acceptée dans Desk, refusée ou retirée : disparition de l'espace personnel de la famille (3 mois par défaut)
puis suppression définitive (2 ans par défaut) — une demande encore en attente ou acceptée n'est, elle, jamais
supprimée automatiquement ; (g) que la page « Départs » est réservée, pour un animateur, aux seules sections dont il a
la charge (l'administrateur voit toute l'unité), tandis que la page « Passage » n'a aucune restriction de ce type ;
(h) que la « section de destination » choisie sur la page « Passage » pour un animé changeant de branche est une
donnée de planification propre au module, jamais écrite dans les données Desk du membre ; (i) que le regroupement par
adresse commune affiché sur la page « Passage » (même technique que la suggestion de catégorie de cotisation) reflète
une adresse partagée, jamais une fratrie déclarée ; (j) que la liste de diffusion supplémentaire proposée au module
Envoi de mails est nommée d'après l'année scoute ciblée, recomposée à chaque envoi, et ne contient jamais que des
demandes acceptées et effectivement encodées dans Desk ; (k) que la page « Prévisions » n'affiche que des chiffres
agrégés (effectifs par section, équilibre filles/garçons, pyramide des âges) — jamais un nom ni une donnée
individuelle — et que le blocage de la bascule d'année scoute tant que des demandes restent ouvertes ne repose que sur
un nombre de demandes, jamais sur leur contenu ; (l) que la réponse de réinscription d'une famille comporte trois
données personnelles distinctes — la décision (et éventuellement la section souhaitée), un commentaire libre chiffré,
et **des prénoms ou noms de TIERS** cités comme souhaits « avec qui » —, que ces noms sont écrits par une famille au
sujet d'enfants d'autres familles, sont chiffrés au repos, ne sont jamais affichés à la famille citée ni recherchables
par leur texte, et ne servent qu'à tenter sans garantie de placer deux enfants dans la même section ; (m) que
l'absence de réponse est un état à part entière (rien n'est enregistré tant qu'une famille n'a pas répondu, et une
famille qui a répondu ne reçoit plus de rappel), et que la réponse de la famille positionne l'indication de départ
mais n'est ni modifiée ni effacée lorsque le staff la corrige ensuite. (n) que la page « Passage » porte, à côté de la
réponse de la famille, une note interne du staff chiffrée au repos, jamais visible par la famille, jamais dans un
export qui lui est destiné et jamais journalisée ; et (o) que la relecture facultative des commentaires libres par une
IA n'a lieu que lorsqu'un chef d'unité lance la répartition automatique, et seulement pour les enfants que cette
répartition va placer, n'envoie que le commentaire (sans le nom de l'enfant ni celui de la famille), n'envoie chaque
commentaire qu'une fois, conserve le résultat chiffré et présenté « à vérifier », et que la section et les amis qu'elle
relève — retenus seulement s'ils désignent sans ambiguïté une section ou un enfant précis — sont utilisés directement
par cette répartition, après le choix du staff et les champs remplis par la famille, sans validation préalable par un
humain ; le staff peut ensuite modifier chaque placement. Ne réduis JAMAIS (l) à « des préférences
» : le fait que ce champ contienne le nom d'un enfant tiers est précisément ce qu'une politique de confidentialité
doit dire. Pour (o), si un connecteur IA est actif, **traite le fournisseur d'IA comme un sous-traitant à part entière
pour ce traitement** — il reçoit du texte rédigé par une famille — et fais-le donc apparaître en section 4 et, s'il
traite hors UE/EEE, en section 5.2 ; si AUCUN connecteur IA n'est actif, retire entièrement le paragraphe « Relecture
facultative des commentaires par une IA », qui décrirait alors une fonctionnalité que cette unité n'a pas.
30. **Rétention et IA du module Locations (module rental)** : Si "rental" est actif, conserve intégralement, sans les
édulcorer : (a) que le délai de conservation d'une réservation se compte **depuis la clôture de l'exercice comptable
contenant le séjour**, jamais depuis le séjour lui-même, et que la valeur par défaut de 7 ans est une aide au
paramétrage et **jamais un conseil juridique** ; (b) que la suppression est **totale** — réservation, lignes de prix,
documents, jetons, relevés, état des lieux, incidents, photos des relevés et des incidents, décompte et emails
rattachés, fichiers compris — et qu'elle s'applique de la même manière à une demande refusée, annulée ou restée sans
suite ; (b bis) que les photos des relevés et des incidents sont **réencodées par le site** avant d'être enregistrées,
réduites et **sans aucune métadonnée** (ni position GPS, ni date de prise de vue, ni appareil), et qu'une photo que
le serveur ne sait pas relire est **refusée**, jamais enregistrée telle quelle, et que ces photos **figurent en
annexe du PDF de l'état des lieux envoyé au locataire** ; (b ter) que le locataire qui signe l'état des lieux sur
place y laisse son nom tapé et sa signature manuscrite **uniquement dans le PDF de l'état des lieux**, qui lui est
envoyé et conservé avec la réservation, et que le site ne garde que son choix (signé, absent, refus, papier) et
l'empreinte du PDF ; (b quater) qu'un état des lieux **signé sur papier** est enregistré avec **la photo de la feuille
signée**, qui porte le nom et la signature manuscrite du locataire comme ceux du gestionnaire : cette photo, réencodée
comme les autres, figure dans le PDF envoyé au locataire et reste rangée avec les documents de la réservation,
accessible aux seuls gestionnaires du bien, jusqu'à la suppression du dossier ; (b quinquies) que la remarque libre
d'un état des lieux minimal (un bien sans liste ni compteurs) est **chiffrée au repos**, figure dans le PDF envoyé au
locataire et est supprimée avec la réservation ; (c) qu'il ne subsiste qu'**une
ligne anonyme** (bien, mois, nombre de jours, montant), sans identifiant, sans jeton, sans fichier et sans rien de
rattachable à une personne, servant uniquement à ce que les totaux annuels restent justes ; (d) qu'un solde auquel
l'unité renonce est clôturé en « montant non recouvré », avec un motif écrit par un gestionnaire, **chiffré**,
interne à l'unité, jamais montré au locataire, et sans aucun e-mail envoyé. **IA** : si "llm_connector"
est également actif, conserve les deux paragraphes sur l'assistance par intelligence artificielle et **traite
explicitement le fournisseur d'IA comme un sous-traitant à part entière** — il reçoit la photo d'un compteur, un nom
de fichier, un objet d'email ou le texte d'un échange, ce qui suffit à en faire un sous-traitant, indépendamment du
fait que ce soit un autre module qui déclenche l'appel : il doit donc apparaître en section 4 et, s'il traite hors
UE/EEE, en section 5.2, avec le mécanisme de garantie applicable (voir aussi les règles 21 et 26). Conserve en
particulier que **l'IA ne décide jamais** : aucune acceptation ou refus de réservation, aucune modification de prix
convenu, aucune imputation de dégât, aucune retenue de caution, aucun remboursement, aucun changement de statut
financier définitif — chaque proposition est validée ou écartée par un gestionnaire, à l'unique exception du
rattachement d'un e-mail par le modèle, que tu dois nommer comme telle. Si "llm_connector" n'est PAS
actif, retire uniquement ces deux paragraphes et garde le reste de la sous-section. **Courrier** : si "inbound_mail"
est aussi actif, conserve le paragraphe « Ce qu'un rattachement décidé apprend au site » tel quel — une adresse
apprise par un rattachement manuel ou par le modèle, protégée comme celle du locataire, visible et retirable par les
gestionnaires, supprimée avec le dossier ; l'empreinte des identifiants des emails envoyés, qui n'est ni un contenu ni
une adresse — et conserve le paragraphe « Aide du modèle pour départager » si "llm_connector" est actif (l'objet, la
date et le texte d'un message y sont transmis au fournisseur d'IA avec le bien, les dates, le groupe et le statut des
réservations possibles ; le modèle choisit seulement parmi elles et son choix **rattache** le message, visiblement
et de façon réversible : même statut de sous-traitant), retire-le sinon. Si "llm_connector" n'est pas actif, retire
aussi, dans le paragraphe sur les emails rattachés et dans celui sur ce qu'un rattachement apprend, la mention du
modèle d'IA.
29. **Module Courrier entrant (module inbound_mail)** : Si "inbound_mail" ne figure PAS dans la liste des modules
actifs ({$modulesText}), retire entièrement la sous-section "Module Courrier entrant" de la section 2.4 ainsi que la
ligne correspondante en section 3.1. Si "inbound_mail" est actif, conserve-la intégralement et sans l'édulcorer.
Conserve en particulier : (a) que la boîte distante n'est **jamais** modifiée — aucun message marqué comme lu,
déplacé, supprimé ni renommé ; (b) que **tous** les messages lus dans les boîtes configurées sont désormais
enregistrés, y compris ceux qu'aucun dossier ne reconnaît — ne réintroduis jamais l'ancienne formulation selon
laquelle un message non reconnu serait ignoré ou jamais enregistré, elle est fausse ; (b bis) que cette archive est
encadrée par trois garanties indissociables qu'il ne faut ni fusionner ni omettre : une **suppression automatique** au
terme d'un délai réglable (90 jours par défaut) des messages que rien ne rattache — ni association, ni proposition
encore en attente —, délai **compté depuis la réception du message par le serveur de messagerie, jamais depuis la
date écrite par l'expéditeur, et non depuis son détachement**, avec un plancher de trente jours après un
détachement ; un **chef d'unité responsable**, seule personne pouvant consulter un message non rattaché, et qui peut
le supprimer lui-même avec ses pièces jointes ; et un **plafond de stockage** dont le dépassement supprime par
anticipation des messages non rattachés — d'abord ceux reçus depuis plus de trois jours, les plus volumineux en
premier — et prévient le superadministrateur, complété d'un plafond des pièces jointes conservées par expéditeur et
par boîte sur 24 heures, au-delà duquel elles ne sont pas enregistrées sans que rien ne soit supprimé. Si
l'administrateur indique avoir modifié le délai, reprends sa valeur,
mais conserve le mécanisme ; (b ter) qu'une pièce jointe non conservée (trop volumineuse, type refusé, plafond
atteint) laisse trace de son **nom, type, taille et raison**, sans son contenu, afin qu'un lecteur sache qu'un fichier
existe dans la boîte d'origine — tandis qu'un logo de signature est écarté sans trace, n'étant pas une pièce jointe ;
(b quater) que le détachement d'un message d'un dossier lui **retire l'accès des gestionnaires de ce dossier** mais ne
le supprime pas sur-le-champ ;  (c) qu'aucune image distante n'est jamais chargée, parce qu'une image invisible dans
un email est un accusé de lecture ; (d) que le type réel d'une pièce jointe est déterminé à partir de son contenu et
jamais de son nom ; (e) que les identifiants de la boîte sont chiffrés, ne sont jamais réaffichés même partiellement,
ne sont accessibles qu'au superadministrateur, et n'apparaissent jamais dans un message d'erreur ; (f) qu'un
gestionnaire pouvant consulter un dossier ne voit que les messages de CE dossier, sans aucune recherche ni liste
générale donnant accès au reste de la boîte, le **chef d'unité** faisant seul exception au titre de la responsabilité
décrite en (b bis) — cette exception est la contrepartie assumée de la conservation, ne la présente pas comme un
élargissement d'accès des gestionnaires. (g) si "camps" est aussi actif, conserve le paragraphe « Ce qu'un
rattachement fait à la main apprend au site (module Camps) » — l'adresse et le nom d'expéditeur d'un message rattaché
à la main deviennent un contact du séjour, chiffré et effaçable comme les autres — et, si "llm_connector" est actif,
le paragraphe « Aide du modèle pour départager (module Camps…) », qui transmet l'objet et le corps d'un message au
fournisseur d'IA pour ordonner des propositions sans jamais rattacher (même statut de sous-traitant que la règle 30) ;
retire ce dernier sans connecteur ; (h) si "finance" est aussi actif, conserve le paragraphe « Reçus reçus par email »
: un reçu n'est enregistré sans confirmation que sur une boîte consacrée à la trésorerie ou lorsque l'expéditeur anime
la section du compte cité, et l'empreinte de contenu conservée contre les doublons ne concerne aucune personne ; et
conserve le paragraphe « Reçus repérés sur l'adresse générale de l'unité » : sur l'adresse générale, le contenu d'une
pièce jointe de type reçu est lu pour reconnaître un reçu, le texte d'un PDF sur le site, et, si "llm_connector" est
actif, une photo ou un scan sans texte est envoyé au fournisseur d'IA pour transcription — au plus un document par
message —, ce qui fait de ce fournisseur un sous-traitant pour ce traitement (section 4, et 5.2 hors UE/EEE, comme pour
la création automatique d'un séjour) ; un reçu reconnu est classé sans compte et le message N'EST PAS rattaché
aux finances, les trésoriers ne voyant que le reçu ; la référence interne du message et de la pièce jointe d'où vient
un reçu est conservée avec lui, sans rien du contenu, pour qu'une relecture ne le recrée jamais. Sans connecteur IA,
retire de ce paragraphe la phrase sur la transcription ; et conserve, dans ces deux paragraphes, qu'un reçu venu
du courrier n'est rapproché seul d'un mouvement bancaire que si son expéditeur réel est vérifié et fait partie du
staff de l'année de réception, le rapprochement étant sinon proposé à un trésorier (règle 31quater) ; (i)
conserve les paragraphes « Notifications internes » et « Adresse de réponse signée » : une notification ne cite que le
dossier, jamais l'expéditeur ni l'objet ; l'adresse de réponse reprend une référence déjà présente dans l'e-mail et
une signature, sans donnée personnelle, et une signature invalide fait une adresse ordinaire. **Le fournisseur de la
boîte mail n'est PAS un nouveau sous-traitant introduit par ce module** : c'est la boîte que l'unité utilise déjà,
ScoutMagic s'y connecte en lecture seule et ne lui transmet aucune donnée. Ne l'ajoute donc ni en section 4 ni en
section 5.2 à ce titre — sauf, conformément à la règle 21, si l'administrateur déclare par ailleurs utiliser ce
fournisseur comme outil de l'unité.
28. **Statistiques d'utilisation et archive de diagnostic (fonctionnalité core, PAS un module)** : Comme pour les
notifications push (règle 23) et la vérification des mises à jour (règle 24), les deux paragraphes de la section 4.1
consacrés aux « Statistiques d'utilisation » et à l'« Archive de diagnostic » concernent le cœur du site, présent sur
toute installation ScoutMagic. Conserve-les TOUJOURS, indépendamment de {$modulesText}, et sans les édulcorer.
Conserve en particulier : (a) que l'envoi des statistiques est optionnel, activable et désactivable par l'unité depuis
la page Configuration > Diagnostic ; (b) que ce rapport **n'est pas anonyme**, puisqu'il contient l'adresse du site — ne
le décris jamais comme anonyme ou anonymisé ; (c) qu'il ne contient aucune donnée de membre (ni nom, ni email, ni
photo, ni contenu), mais des compteurs agrégés, des informations techniques sur le logiciel et l'hébergement, et le
vocabulaire Desk décrit en (c quater) ; (c quater) que le rapport porte les **libellés fédéraux** que l'unité a
importés de Desk — fonctions, branches et catégories de tarif — ainsi que, parmi les fonctions et les branches, ceux
que le site n'a pas su rattacher à ses propres tables, pour que le mainteneur puisse les ajouter dans une version
suivante ; que ce sont des mots de la
fédération et jamais une donnée de personne ; qu'aucun **nom de section** n'est transmis, parce qu'il est choisi par
l'unité et l'identifie bien plus qu'un libellé fédéral ; et qu'aucun dénombrement de personnes n'accompagne ces
libellés — le receveur compte des installations, jamais des membres ;
(c bis) que si le site a été remonté ailleurs depuis une sauvegarde emportée, le rapport porte en plus l'identifiant
technique de l'installation d'origine, pour qu'un déménagement ne soit pas compté comme deux unités — c'est un
identifiant de site, jamais une donnée de personne, et il n'apparaît que sur une installation effectivement restaurée ;
(c ter) que les paragraphes « Sauvegarde hors site » de la même section décrivent une fonctionnalité optionnelle que
l'unité raccorde et déraccorde elle-même, et doivent conserver : que le compte Google et le projet appartiennent à
l'unité et que l'équipe ScoutMagic ne reçoit rien ; que l'autorisation demandée est la portée étroite `drive.file`,
limitée aux fichiers créés par ce site ; **qu'une fois raccordée, la destination reçoit un envoi automatique toutes
les vingt-quatre heures, et que l'archive déposée RÉSIDE DURABLEMENT chez Google** — ce n'est pas une transmission le
temps d'un échange, et c'est ce qui fait de Google un **sous-traitant au sens de l'article 28** pour cette copie, avec
un **stockage possible hors de l'Espace économique européen** couvert par les garanties de l'article 46 ; que
l'archive est chiffrée AVANT de quitter le serveur avec une phrase de passe **générée par le site** et conservée avec
ses clés — consultable et régénérable par un administrateur depuis Configuration > Maintenance — de sorte que Google
ne détient qu'un fichier chiffré dont il n'a pas la clé ; que la galerie photo n'est pas envoyée sauf réglage
explicite ; que les archives conservées chez la destination sont éclaircies — la plus récente, puis une par semaine
sur le mois écoulé, puis une par mois au-delà, soit des copies remontant jusqu'à environ un an — puis bornées en
nombre et en volume, tout le reste étant supprimé automatiquement ; et que le déraccordement efface le jeton et
les identifiants et arrête tout —
dépôts comme purges — en laissant à l'unité les sauvegardes déjà déposées, dont la suppression relève alors d'elle
seule. Ne décris jamais ce raccordement comme actif par
défaut, ni l'envoi comme déclenché à la main, ni la phrase de passe comme choisie par l'unité, ni ce dépôt comme un
simple transit, ni ce raccordement comme donnant à qui que ce soit un accès au Drive au-delà des fichiers que ce site
a créés ;
(d) que l'archive de diagnostic reste sur le serveur et n'est **jamais transmise automatiquement** (ni tâche
planifiée, ni courriel, ni envoi décidé par le site), mais qu'un administrateur peut la transmettre lui-même au
support ScoutMagic en la joignant à un ticket, après avoir vu son contenu et sa taille et coché explicitement qu'il
l'accepte — et que cette transmission fait de l'équipe ScoutMagic une **sous-traitante** au sens de l'article 28 RGPD
pour les adresses IP et identifiants internes que l'archive contient ; ne présente jamais cette transmission comme
automatique, ni comme impossible ; (d bis) qu'une **copie réduite et anonymisée** de cette archive — adresses IP,
comptes, adresses e-mail et identifiants de membres reconnaissables remplacés par des jetons sans correspondance
conservée ; configuration détaillée du serveur, paramètres du site, description du ticket et identifiant de
l'installation retirés — peut être lue par le triage automatique des signalements sur le dépôt public du logiciel,
mais **uniquement** si un administrateur a lui-même cité la référence du ticket dans un signalement public ; qu'elle
est produite à la demande, jamais conservée, et lue par un service d'intelligence artificielle exécuté sur
l'infrastructure de GitHub, ces deux prestataires établis aux États-Unis étant alors sous-traitants pour cette copie
(section 4 et section 5.2) — dis-le tel quel, sans présenter cette copie comme l'archive elle-même ni comme un envoi
automatique ; (e) qu'elle peut contenir des adresses IP issues des journaux du serveur web et des
identifiants internes de membres, mais aucun nom, adresse email ni contenu de membre. (f) que **l'ouverture d'un
ticket de support transmet toujours un rapport d'utilisation**, même sur une installation où l'envoi quotidien est
désactivé : c'est ce qui permet au mainteneur de savoir quelle version et quel hébergement ont produit le problème
signalé, et cela ne réactive pas l'envoi quotidien pour autant — le rapport part parce qu'un administrateur a cliqué,
jamais parce qu'une tâche s'est exécutée. Dis-le explicitement plutôt que de laisser croire qu'un refus des
statistiques empêche toute transmission de ces compteurs. Si l'administrateur indique que l'envoi de statistiques est
désactivé chez lui, tu peux le préciser, mais conserve la description du traitement (la fonctionnalité reste présente
et réactivable), y compris ce point (f). (g) que le rapport porte, quand le module « Fréquentation »
(`usage_stats`) est actif, le **nombre de pages ouvertes par module** sur les douze derniers mois, et **jamais le
détail page par page**, qui ne quitte pas le site. (h) que le rapport porte aussi la **liste des libellés de
fonctions et des types de cotisation** que les exports Desk de l'unité contiennent — les libellés seuls, qui sont le
vocabulaire de la fédération, sans aucun membre, sans indiquer qui porte quoi, et sans nom de section. Ils permettent
au mainteneur de savoir qu'une fonction ou un tarif nouveau est apparu et doit être pris en charge par le logiciel.
Dis-le sans le présenter comme une donnée de membre : ce sont des libellés de configuration, pas des personnes.

33. **Tickets de support reçus (module support_dashboard, installation receveuse uniquement)** : Ce module ne se
charge que sur l'installation qui **reçoit** les tickets des autres — il porte `visible_when: ["statistics_receiver"]`
et n'existe sur aucune installation d'unité. S'il ne figure PAS dans la liste des modules actifs ({$modulesText}),
n'ajoute rien à ce titre : une unité ordinaire n'est pas concernée, et décrire ce traitement chez elle serait faux.
S'il est actif, dis que cette installation **reçoit et conserve les tickets de support envoyés par d'autres
installations ScoutMagic**, ce qui en fait la **responsable du traitement** pour ces données et non un simple
hébergeur. Conserve en particulier : (a) que chaque ticket contient une description écrite par un administrateur au
sujet de sa propre installation et une adresse de contact pour lui répondre, toutes deux chiffrées au repos ; (b) que
l'archive de diagnostic éventuellement jointe peut contenir des adresses IP et des identifiants internes de membres de
l'unité émettrice, qu'elle est chiffrée au repos et réservée au super-administrateur, et qu'elle est supprimée 90
jours après la clôture du ticket et au plus tard un an après sa réception — fichier compris, jamais seulement la
référence ; (c) que le ticket lui-même, ses métadonnées et la note de résolution sont conservés deux ans ; (d) que
rien ne repart vers l'instance émettrice : le ticket est à sens unique et la réponse se fait par courriel ordinaire ;
(e) **Extrait de triage** — si les sous-traitants du triage automatique indiquent « {$issueTriage} » et que cette
valeur est « Non configuré », n'écris rien à ce sujet : aucun extrait ne peut quitter cette installation. Sinon, dis
que, lorsqu'un signalement public sur le dépôt GitHub du logiciel cite la référence d'un ticket, cette installation
sert au triage automatique de ce signalement une **copie réduite et anonymisée** de l'archive du ticket — adresses IP,
comptes, adresses e-mail et identifiants de membres reconnaissables remplacés par des jetons ; configuration
détaillée, paramètres du site, description du ticket et identifiant de l'installation retirés —, produite
à la demande et jamais conservée, chaque envoi étant inscrit au journal ; cette copie est lue par un service
d'intelligence artificielle sur l'infrastructure de GitHub, et les prestataires nommés ci-dessus sont des
sous-traitants pour ce traitement, à décrire en section 4 et, puisqu'ils traitent hors UE/EEE, en section 5.2 avec
le mécanisme de garantie applicable.
**Analyse transversale par IA** : si "llm_connector" est également actif, conserve le paragraphe correspondant et
**traite explicitement le fournisseur d'IA comme un sous-traitant à part entière pour ce traitement** — il reçoit la
catégorie, la description et la note de résolution de tickets rédigés par des personnes identifiables chez d'autres
unités, ce qui suffit à en faire un sous-traitant, indépendamment du fait que l'appel passe par l'API d'un autre
module : il doit donc apparaître en section 4 et, s'il traite hors UE/EEE, en section 5.2, avec le mécanisme de
garantie applicable (voir aussi les règles 21, 26 et 32). Dis aussi que **l'adresse de contact, l'URL de l'instance et
l'identifiant d'installation ne sont jamais transmis** au fournisseur, et que l'analyse ne se déclenche que sur un
geste explicite d'un super-administrateur, jamais à l'affichage d'une page. Si "llm_connector" n'est PAS actif, retire
uniquement ce paragraphe : sans connecteur, le bouton n'est pas proposé et aucune donnée ne sort.

34. **Fréquentation (module usage_stats)** : s'il ne figure PAS dans la liste des modules actifs
({$modulesText}), retire le paragraphe correspondant de la section 4.1 : rien n'est compté. S'il est actif,
conserve-le et n'édulcore rien. Conserve en particulier : (a) que le site compte les **pages ouvertes**, par mois et
par grande catégorie de public (visiteur anonyme, membre identifié, staff) ; (b) que le comptage porte sur le
**motif** de la page (« la page d'un membre ») et jamais sur l'adresse consultée, de sorte qu'**aucun identifiant de
membre n'est enregistré** — ne décris jamais ce traitement comme un suivi de navigation, un profilage ou une mesure
d'audience nominative, il n'en est pas un ; (c) qu'**aucun cookie n'est déposé** pour cette mesure et que c'est la
raison pour laquelle elle n'apparaît dans aucune catégorie des préférences de cookies — un lecteur qui ne l'y trouve
pas doit lire ici pourquoi ; (d) qu'aucune adresse IP, aucun navigateur et aucun parcours individuel ne sont conservés
; (e) que ces compteurs restent sur le serveur, à l'exception du total par module lorsque l'envoi quotidien de
statistiques est activé (règle 28) ; (f) qu'ils sont supprimés après trois années scoutes. N'invente aucun
sous-traitant pour ce traitement : il n'en engage aucun.

31. **Module Encadrement (module leadership)** : Si "leadership" ne figure PAS dans la liste des modules actifs
({$modulesText}), retire entièrement la sous-section "Module Encadrement" de la section 2.4. Si "leadership" est
actif, conserve-la intégralement et sans l'édulcorer. Ce module **ne collecte aucune donnée nouvelle** : il relit ce
que l'import Desk a déjà enregistré et le présente autrement, et sa seule table stocke la correspondance entre une
formulation de niveau de formation et une étape normalisée — une information sur un mot, jamais sur une personne.
Conserve en particulier, car ce sont les points sur lesquels une omission serait trompeuse : (a) qu'aucune information
relative à un CQA ou à un extrait de casier judiciaire n'est stockée sous quelque forme que ce soit, et qu'aucune page
n'affiche jamais qu'un tel document serait en ordre, manquant, valide ou expiré — le site se borne à répercuter le
signalement « candidat » de Desk et l'approche des 20 ans, la vérification se faisant dans Desk ; (b) que la note
d'unité, unique pour toute l'unité, **n'est pas chiffrée au repos** (comme tout le contenu éditable du site) et que la
page qui la porte invite explicitement à n'y consigner aucune information sensible ; (c) que les quatre pages du
module sont réservées aux chefs d'unité, tandis que le parcours de formation affiché sur la page personnelle d'un
membre n'est visible **que par ce membre lui-même**, jamais par un chef consultant sa page. Ce module n'introduit
**aucun sous-traitant** et ne fait **aucun appel à une IA** : ne l'ajoute ni en section 4 ni en section 5.2.

31ter. **Campagnes de paiement (module finance)** : Si "finance" est actif, conserver dans la sous-section "Module
Finances" de la section 2.4 : (a) qu'une campagne de paiement facture un montant à chaque membre d'une liste, avec
**une créance et une communication structurée par membre** — une famille de trois enfants reçoit trois demandes ; (b)
que le fichier Excel chargé pour créer la campagne est conservé chiffré au repos, avec une copie de ses colonnes
servant à personnaliser les rappels dans la campagne, et que ces deux éléments sont supprimés lorsque l’année scoute
de la campagne sort de la fenêtre de conservation des imports Desk (2 années scoutes par défaut) — la campagne, ses
montants et ses créances étant, eux, conservés comme données comptables. Les variables copiées dans un rappel déjà
préparé suivent
la conservation du publipostage : 18 mois après le dernier envoi, sans suppression tant qu’un brouillon, un test ou
un envoi en cours les utilise, et sept jours pour une audience sans message associé. La purge de la source de campagne
ne supprime pas cette copie et n’empêche pas l’envoi du brouillon existant ; (c) que la note interne écrite par un
trésorier au sujet d'une créance est du texte libre chiffré au repos, visible des seuls trésoriers autorisés sur le
compte, **jamais** communiquée à la famille ni reprise dans un rappel, et jamais inscrite dans le journal d'audit
; (d) que le membre
facturé est désigné par son identifiant interne et jamais par un nom réenregistré dans la campagne ; (e) qu'aucune
donnée de carte bancaire n'est jamais collectée — les paiements se font par virement ; (f) que lorsque le trésorier
prévient les familles, **une seule notification agrégée par compte** est créée pour chaque compte lié aux membres
concernés (parent comme animé), portant le montant restant dû et le prénom des membres, et que le mode discrétion des
réglages de notifications retire ce montant de la notification poussée sur l'appareil sans toucher au centre de
notifications ; (g) que le code QR de paiement transmis dans un rappel ou affiché sur la page d'un membre est servi
par une adresse portant un jeton dérivé de l'identifiant de la créance, ne donnant accès qu'au montant et à la
communication de cette seule créance — aucun nom, aucune autre créance — et que le code n'est jamais conservé mais
régénéré à chaque affichage. Cette fonctionnalité n'introduit **aucun sous-traitant** et ne fait **aucun appel à une
IA** : ne l'ajoute ni en section 4 ni en section 5.2.

31quater. **Lecture et rapprochement des reçus par IA (module finance)** : Si "finance" ET "llm_connector" sont
actifs, conserve dans la sous-section "Module Finances" de la section 2.4 les paragraphes « Extraction automatique
par IA » et « Rapprochement d'un reçu avec un mouvement par IA », en traitant le fournisseur d'IA comme un
sous-traitant à part entière (section 4, et 5.2 s'il traite hors UE/EEE). Conserve en particulier : (a) que la
lecture d'un reçu vaut pour TOUT reçu, y compris celui arrivé par e-mail, qui peut être le document d'un tiers ; (b)
que le rapprochement envoie au fournisseur le montant, la date et le commerçant lus sur le reçu, et la date, le
montant et le libellé bancaire des mouvements candidats (environ trois semaines autour de la date du reçu), une fois
par reçu au plus ; (c) qu'un reçu arrivé par e-mail n'est associé à un mouvement et classé sur son compte sans
confirmation que si l'expéditeur réel est vérifié et fait partie du staff de l'année de réception — sinon le
rapprochement est seulement proposé, et un trésorier le confirme ou le refuse. Sans "llm_connector", retire ces deux
paragraphes mais conserve le paragraphe « Rapprochement d'un reçu arrivé par e-mail », qui vaut aussi pour le
rapprochement par les règles, sans IA.

32. **Module Cotisations (module fees)** : Si "fees" ne figure PAS dans la liste des modules actifs ({$modulesText}),
retire entièrement la sous-section "Module Cotisations" de la section 2.4. Si "fees" est actif, conserve-la
intégralement et sans l'édulcorer. Précise les deux finalités du barème :
les montants chiffrent les écarts en euros et
contrôlent les prix des cotisations pour l'année scoute confirmée ;
les dates déterminent le tarif Invités et le décompte retenu pour Couple/Familial.
Conserve en particulier : (a) que la photographie du roster prise à chaque import
Desk ne contient **aucun nom ni aucune date de naissance**, uniquement un identifiant interne de membre et des codes
(catégorie tarifaire, section, rôle de la fonction, niveau de formation, départ annoncé), ainsi que les faits
opérationnels de première date connue, complétude des dates et présence précédente décrits en 2.2 ;
(b) que cette photographie
est désormais prise par le cœur du site à chaque import, et non par ce module — elle existe donc même si le module n'a
jamais été activé — et qu'elle suit la durée de conservation des imports Desk décrite en section 3.1 (années scoutes,
2 par défaut), parce qu'elle est le seul état passé du roster que le site garde ; (c) que le module **n'écrit jamais
dans Desk** et n'adresse **aucune demande de paiement à une famille**. Conserve aussi (d) que le motif écrit par un
chef d'unité pour écarter un foyer de la vérification est du texte libre pouvant décrire une situation familiale,
qu'il est chiffré au repos, qu'il n'apparaît jamais dans le journal d'audit, et que l'adresse d'un foyer écarté n'est
enregistrée que sous forme d'index de recherche chiffré, jamais en clair ; (e) que les factures importées sont
conservées sans aucun nom — les personnes qu'une ligne facture nommément sont rapprochées des fiches annuelles à
l'import et **seul l'identifiant interne du membre reconnu est enregistré**, une personne non reconnue devenant une
ligne anonyme qui préserve le compte ; (f) que le PDF de la facture, qui contient lui des noms et des dates de
naissance, n'est conservé que si le chef d'unité le demande explicitement ET que le module Finances est actif — il
devient alors un justificatif de dépense ordinaire de ce module, chiffré au repos et soumis à SA durée de conservation
; sans cette demande, ou sans le module Finances, aucun PDF n'est conservé et la vérification est identique. Ne
présente jamais cette conservation du PDF comme automatique. Conserve enfin (g) la recherche facultative des montants
du barème : le module n'introduit **aucun sous-traitant de son propre fait** et ne traite **aucune donnée
personnelle** dans cette fonction, mais elle produit deux flux sortants qu'il faut dire. Si "llm_connector" est actif,
conserve le paragraphe correspondant et dis explicitement : (1) que le serveur consulte en lecture seule une page
publique du site de la fédération, dont l'adresse est un réglage du site — requête sortante vers un tiers, sans aucune
donnée personnelle ni aucune donnée de l'unité transmise, ce tiers n'étant PAS un sous-traitant (même raisonnement que
la règle 24 pour GitHub : ne l'ajoute ni en section 4 ni en section 5.2) ; (2) que le texte de cette page publique est
ensuite transmis au fournisseur d'IA configuré, ce qui **fait de ce fournisseur un sous-traitant à part entière pour
ce traitement**, indépendamment du fait que ce soit le module Cotisations qui déclenche l'appel — il doit donc
apparaître en section 4 et, s'il traite hors UE/EEE, en section 5.2, avec le mécanisme de garantie applicable (voir
aussi les règles 21 et 26) ; (3) qu'aucune donnée de membre, de foyer ou de facture n'est jamais envoyée lors de cette
recherche, et que le résultat n'est jamais enregistré automatiquement — les montants sont pré-remplis à l'écran et
validés à la main par un chef d'unité. Si "llm_connector" n'est PAS actif, retire uniquement ce paragraphe : sans
connecteur, le bouton n'est pas proposé et aucune requête sortante n'est faite.

33. **Module Attestations (module attestations)** : Si "attestations" ne figure PAS dans la liste des modules actifs
({$modulesText}), retire entièrement la sous-section "Module Attestations" de la section 2.4. Si "attestations" est
actif, conserve-la intégralement et sans l'édulcorer, et assure-toi que la section 3.1 dit explicitement qu'il n'y a
**aucune purge automatique** des documents privés. Conserve en particulier : (a) que le PDF déposé contient les
attestations nominatives de TOUTE l'unité dans un seul document et qu'il n'est **jamais conservé** — il est supprimé
aussitôt après le découpage, que celui-ci ait réussi ou échoué ; (b) que le rapprochement se fait **sur le seul nom**,
seule information que le document porte, et que le nom tel qu'imprimé est conservé chiffré sur la ligne le temps de la
vérification humaine ; (c) que chaque attestation découpée est chiffrée au repos et rattachée à son membre, donc
lisible des seuls comptes liés à ce membre **et des chefs d'unité**, ces derniers depuis la fiche du membre et pour
lui renvoyer son document — jamais un animateur de section — et que **chaque ouverture et chaque renvoi sont consignés
au journal d'audit** ; ne présente jamais ces documents comme inaccessibles au staff ; (d) que l'envoi par e-mail est
une **décision explicite du chef d'unité, jamais automatique**, que l'attestation part **en pièce jointe** à la
dernière adresse connue du membre dans Desk — ce qui est précisément ce qui permet à une famille ayant quitté l'unité
d'être atteinte — et qu'aucune adresse nouvelle n'est collectée ; (e) qu'un envoi refusé n'est **jamais réessayé
automatiquement** — une attestation reçue deux fois est pire qu'une attestation reçue une fois — et qu'un membre dont
le site ne connaît aucune adresse est simplement compté comme tel, son attestation restant sur sa page ; (f) qu'une
seule notification par compte est envoyée, jamais une par enfant, qu'elle ne porte que le libellé du lot, et que son
canal e-mail est désactivé puisque l'attestation arrive déjà par e-mail ; (g) qu'un chef d'unité peut reprendre un lot
entier, ce qui supprime définitivement les documents que ce lot avait déposés (fichiers compris) sans rattraper les
e-mails déjà partis ; (h) que le journal ne contient que des compteurs et des identifiants numériques. Ce module
n'introduit **aucun sous-traitant** et ne fait **aucun appel à une IA** : ne l'ajoute ni en section 4 ni en section
5.2.

33bis. **Module Documents officiels (module official_documents)** : Si "official_documents" ne figure PAS dans la
liste des modules actifs ({$modulesText}), retire entièrement la sous-section "Module Documents officiels" de la
section 2.4. Si "official_documents" est actif, conserve-la intégralement et sans l'édulcorer. Conserve en
particulier : (a) que **seule la version signée sur papier a une valeur** — ce que le site produit est un brouillon de
pré-remplissage, il n'existe ni signature électronique, ni renvoi du document signé, ni vue staff sur ces données, et
ne présente jamais cette absence comme une limitation temporaire ; (b) que les données reprises sur le document
viennent des fiches membres déjà décrites en section 2.2 — nom du membre, branche, unité, et nom, prénom et adresse
postale de l'animateur responsable de sa section — et qu'**aucune n'est collectée à cette occasion** ; (c) que ce que
le parent saisit **sur l'autorisation parentale** (son nom, sa qualité, les dates, le lieu) n'est **enregistré nulle
part** : ces valeurs ne vivent que le temps de la requête ; (c bis) que la **fiche santé**, elle, **est conservée** —
c'est son intérêt, saisie une fois et réutilisée — qu'elle est **chiffrée au repos**, que tout y est facultatif, que la
famille peut **tout effacer** définitivement d'un bouton, et qu'**aucun animateur, aucun chef d'unité et aucun
administrateur n'y a accès depuis le site** : le seul chemin vers l'unité est le papier imprimé et signé. Ne présente
jamais le module comme ne conservant rien — c'était vrai de la seule autorisation parentale ; (c ter) que la fiche
santé est **effacée automatiquement après dix-huit mois sans usage** (durée réglable par l'unité), que le compteur
repart aussi bien sur une modification que sur une **impression** du document, et que cet effacement est
**définitif et silencieux** — pas de corbeille, pas d'avertissement préalable, aucun message envoyé à la famille ;
n'invente pas de notification de conservation ; (c quater) que la conservation de la fiche santé repose sur le
**consentement explicite** de la personne qui l'enregistre — le parent ou le membre, art. 9.2.a du RGPD — et **jamais
sur l'intérêt légitime**, qui ne lève pas l'interdiction de traiter des données de santé : une case, jamais cochée
d'avance, est recueillie avant le premier enregistrement ; sans elle rien n'est enregistré ; pour une fiche créée avec
la case, le site garde la date de l'accord et le compte qui l'a donné, et ne le redemande pas à chaque modification ;
les fiches enregistrées **avant l'introduction de la case** n'ont pas d'accord enregistré : dis-le, elles restent
lisibles et modifiables sans la case et la personne peut les effacer à tout moment ; l'accord se **retire à tout
moment** par « Tout effacer », qui supprime la fiche et retire l'accord du même geste, une nouvelle saisie le
redemandant ;
l'intérêt légitime ne vaut, dans ce module, que pour le pré-remplissage de l'autorisation parentale, qui ne conserve
rien — donne ce consentement comme base légale de la fiche santé ; (d) que le PDF produit
**ne touche jamais le disque** et n'est conservé en aucune copie ;
(e) que l'accès est réservé aux comptes liés à ce membre, revérifié à chaque action, **sans exception pour un chef
d'unité ni pour un administrateur**, la seule voie pour un administrateur étant la substitution temporaire de membre,
visible à l'écran tant qu'elle dure ; (f) que le journal ne porte ni valeur saisie, ni nom, ni contenu de document —
l'accord à la conservation d'une fiche
santé et son effacement y sont notés, qu'il vienne du bouton ou de la conservation, avec le seul identifiant du membre
(et le compte qui a agi pour l'accord et le bouton). Ce
module n'introduit **aucun sous-traitant** et ne fait **aucun appel à une IA** : ne l'ajoute ni en section 4 ni en
section 5.2.

33ter. **Module Covoiturage (module covoiturage)** : Si "covoiturage" ne figure PAS dans la liste des modules actifs
({$modulesText}), retire entièrement la sous-section "Module Covoiturage" de la section 2.4 et l'entrée "Covoiturages"
des durées de conservation. S'il est actif, conserve-les intégralement et sans les édulcorer, en particulier : (a) que
les noms (conducteur, famille, enfants), les numéros de téléphone et la note d'un conducteur sont **chiffrés en base** ;
(b) que le numéro est **recopié** au moment où la personne le confirme, pré-rempli depuis sa fiche mais modifiable, et
n'est jamais relu depuis la fiche ensuite ; (c) qu'un numéro n'est montré **qu'à l'autre partie d'une demande**,
celui de la famille au conducteur dès la demande, celui du conducteur à la famille une fois la demande acceptée,
jamais aux animateurs, et que les animateurs d'une section concernée, le Staff d'Unité et les
administrateurs voient qui monte dans quelle voiture ; (d) que le point de rendez-vous d'un conducteur est visible de
tous les membres et ne doit pas être une adresse personnelle ; (e) qu'un covoiturage est **effacé automatiquement**
après sa dernière date, au bout d'un délai réglable (30 jours par défaut, sauf réglage contraire), avec tout ce qu'il
contient. Le géocodage du lieu d'une sortie relève du paragraphe "Fond de carte et géocodage" (règle 22bis) — il a lieu
en tâche de fond ET pendant qu'un animateur saisit ce lieu, toujours depuis le serveur du site, jamais depuis le
navigateur, avec un cache qui ne conserve pas l'adresse elle-même : ce n'est jamais une donnée personnelle qui part.
Le formulaire d'offre géocode aussi (Nominatim), depuis le serveur, le point de rendez-vous saisi par le
conducteur — un lieu visible de tous, jamais une adresse personnelle (point d) —, puis demande la durée du trajet
au serveur de démonstration d'OSRM (router.project-osrm.org, données OpenStreetMap) pour suggérer une heure de
départ : seulement
deux coordonnées, le point de rendez-vous saisi par le conducteur et le lieu de la sortie, jamais une
donnée personnelle ; conserve cette mention.
Le bouton « Itinéraire » d'un covoiturage propose Plans (maps.apple.com), Google Maps (www.google.com) et Waze
(waze.com) : le lecteur choisit, son choix n'est pas mémorisé, rien ne part tant qu'il ne choisit pas, et c'est
alors son propre appareil qui contacte ce service avec le lieu de la sortie pour destination ; ces trois services
ne sont **PAS des sous-traitants** : ne les place jamais en section 4 ni en section 5.2. Conserve cette mention.
Ce module ne fait **aucun appel à une IA** et n'introduit aucun autre sous-traitant.

33quater. **Module Réseaux sociaux (module social)** : Si "social" ne figure PAS dans la liste des modules actifs
({$modulesText}), ou si les réseaux sociaux raccordés indiquent « {$socialPublishing} » et que cette valeur est « Non
configuré », retire entièrement la sous-section "Module Réseaux sociaux" de la section 2.4, le paragraphe "Meta" de la
section 4.2 et la ligne "Raccordement à Facebook et Instagram" de la section 5.2 : aucun compte n'est raccordé et rien
ne part vers Meta. Sinon, conserve-les intégralement et sans les édulcorer, en ne citant que les comptes réellement
raccordés, en particulier : (a) que l'unité relie **sa propre** Page Facebook et/ou **son propre** compte Instagram
professionnel au moyen de **sa propre** application Meta ; (b) que le site **ne publie jamais de lui-même** :
chaque publication est décidée par un animateur, est **publique** et ne peut pas être reprise depuis le site ; qu'elle
contient un titre, une légende et une image — pour un album, sa photo de couverture **systématiquement floutée**, pour
une actualité, son image déjà publique et, sur Facebook, son lien, pour une communication libre, une photo de la galerie
(floutée elle aussi) ou une image téléversée par l'animateur, qui part telle quelle — que Meta récupère par un lien
temporaire d'une heure ; et que l'historique des publications (quoi, où, quand, par quel compte) est conservé pour ne
jamais publier deux
fois au même endroit ; (c) que les autorisations délivrées par Meta
sont **chiffrées en base**, que le journal ne nomme aucun compte et ne contient aucune autorisation ; (d) que Meta
Platforms Ireland Limited peut transférer ces données vers Meta Platforms, Inc. aux États-Unis, à décrire en section 5.2
avec le mécanisme applicable (cadre de protection des données UE–États-Unis et clauses contractuelles types). Ce module
ne fait **aucun appel à une IA**.

33quinquies. **Module Migration de données (module data_migration)** : Si "data_migration" ne figure PAS dans la liste
des modules actifs ({$modulesText}), retire entièrement la sous-section "Module Migration de données" de la section 2.4
et la ligne « Fichiers déposés pour la migration de données » de la section 3.1. S'il est actif, conserve-les. Conserve
en particulier : (a) que le fichier déposé peut contenir des données personnelles et n'est lu que le temps de l'import ;
(b) qu'il est **effacé automatiquement au plus tard 24 heures** après la fin de l'import, son abandon ou son dernier
mouvement, même si le module est désactivé entre-temps, qu'il n'est jamais extrait sur le disque ni inclus dans une
sauvegarde, et que les seules copies faites pendant l'import (une pièce jointe ou une image, le temps de l'enregistrer)
sont placées au même endroit et effacées selon la même règle ; (c) que les données importées
suivent ensuite les règles du module qui les accueille ; (d) que le site garde, sans donnée personnelle, la
correspondance entre les références de l'ancien site et les éléments importés, et que le bilan ne montre jamais le nom
d'une personne ; (e) qu'aucun courriel ni aucune notification n'est envoyé par un import ; (f) le paragraphe « Copie
d'un calendrier en ligne » : l'import ICS télécharge une seule fois le fichier de l'agenda dont l'adresse est indiquée,
sans envoyer aucune donnée de l'unité au serveur de cet agenda, et l'adresse n'est pas conservée (seulement une
empreinte). Si "calendar" ne figure PAS dans la liste des modules actifs, retire ce paragraphe et la mention des
événements de calendrier ; (g) si "gallery" est aussi actif, le paragraphe « Galeries photo » : la page de chaque album
importé est consultée une fois sur le site qui l'héberge, comme pour un album externe ajouté à la main, sans aucune
donnée de membre ; si "gallery" n'est pas actif, retire ce paragraphe ; (h) que le fichier est déposé, et peut être
effacé, par l'administrateur du site seul (jamais par un chef d'unité ni par un animateur). Ce module n'introduit
**aucun sous-traitant** et ne fait **aucun appel à une IA** : ne l'ajoute ni en section 4 ni en section 5.2.

34. **Assistant d'aide (fonctionnalité du cœur du site, section 2.8)** : Cette section ne dépend d'aucun module — elle
dépend uniquement de la présence d'un connecteur IA actif. Si "llm_connector" ne figure PAS dans la liste des modules
actifs ({$modulesText}), ou si {$providerInfo} n'indique aucun fournisseur actif, retire entièrement la sous-section «
2.8. Assistant d'aide » : sans fournisseur, l'assistant n'est pas proposé et aucune question ne sort jamais du site.
Si un connecteur IA est actif, conserve-la intégralement et sans l'édulcorer, et **traite le fournisseur d'IA comme un
sous-traitant à part entière pour ce traitement** — il reçoit du texte écrit librement par un utilisateur, ce qui
suffit à en faire un sous-traitant : il doit donc apparaître en section 4 et, s'il traite hors UE/EEE, en section 5.2,
avec le mécanisme de garantie applicable (voir aussi les règles 21 et 26). Conserve en particulier, car une omission
serait ici trompeuse : (a) que **seule la question écrite par la personne** est transmise, et rien d'autre — ni son
nom, ni son adresse email, ni son identifiant ; (b) que **l'assistant ne consulte jamais la base de données**, sous
aucune forme, agrégée ou anonymisée, et qu'il n'a aucun moyen technique d'y accéder — ne présente jamais cela comme
une simple consigne donnée au modèle ; (c) que la conversation n'est conservée nulle part, disparaît à la déconnexion
et après une heure d'inactivité, et que le journal du site n'en retient que des compteurs, jamais le texte des
questions ; (d) que la recherche dans l'aide, elle, fonctionne entièrement sur l'appareil de la personne, sans aucun
appel extérieur, et reste disponible sans fournisseur d'IA. N'invente aucune durée de conservation pour les
conversations : il n'y en a pas, elles ne sont pas stockées.

35. **Boîtes témoins de délivrabilité (fonctionnalité du cœur du site, PAS un module)** : Comme les notifications push
(règle 23), les deux paragraphes de la section 4.1 sur les boîtes témoins et sur le choix du relais par fournisseur de
messagerie concernent une fonctionnalité du cœur du site, présente sur toute installation ScoutMagic
indépendamment de {$modulesText}. Conserve-les TOUJOURS intégralement et ne les conditionne jamais à la liste des
modules actifs. Conserve en particulier, car une omission serait ici trompeuse : (a) que la copie envoyée à une boîte
témoin porte **le texte réel du publipostage** — celui que toutes les familles reçoivent — mais **jamais ce que le
site fabrique pour une personne en particulier** : ni le lien de désinscription d'un membre, qui permettrait d'agir à
sa place et ne sort pas du message qui lui est adressé, ni, sur un publipostage personnalisé, **la moindre valeur
tirée du fichier de l'unité** — chaque champ de fusion porte dans la copie le nom de sa propre colonne ; (b) que les
fournisseurs qui hébergent ces boîtes sont des **sous-traitants à part entière** pour ces copies, choisis par l'unité
en décidant où elle ouvre ces boîtes, et qu'ils relèvent de la section 5.2 si ces boîtes sont hébergées hors de
l'Espace économique européen ; (c) que les copies ne partent que vers des boîtes **appartenant à l'unité**, jamais
vers un service d'analyse extérieur, et qu'**aucune adresse de famille** n'y figure ; (d) que le site **supprime
chaque copie** de la boîte témoin après avoir relevé son dossier d'arrivée, et ne conserve que ce constat ; (e) que
l'option est **désactivée par défaut** et que, tant qu'elle ne l'est pas, aucune copie ne part nulle part. Le choix du
relais par fournisseur de messagerie **n'introduit aucun sous-traitant supplémentaire** : ne le présente jamais comme
tel, puisqu'il ne fait que désigner lequel des relais déjà déclarés est essayé en premier. Conserve de même le
paragraphe « Rattachement d'un domaine à son fournisseur de messagerie » : pour compter une adresse sur un domaine
personnel chez son vrai fournisseur, le site lit une fois par jour, en tâche de fond et jamais au moment d'un envoi,
les **enregistrements MX** publics des domaines auxquels il envoie un publipostage et de ceux des boîtes témoins ;
**seul le nom de domaine est interrogé, jamais l'adresse**, il ne conserve que le rapprochement
domaine → fournisseur sans aucune adresse, le domaine y étant **chiffré au repos**, et cette lecture passe par
le résolveur DNS de l'hébergeur : elle
n'introduit **aucun nouveau sous-traitant**. Conserve aussi, en section
3.1, la puce « Résultats des boîtes témoins » : deux jours avant qu'une copie introuvable soit déclarée jamais
arrivée, puis quatre-vingt-dix jours pour le constat qui en reste ; et la puce « Domaines destinataires rattachés à
un fournisseur de messagerie » : relu au plus tard tous les sept jours, oublié cent quatre-vingts jours après le
dernier message vers ce domaine (publipostage ou copie vers une boîte témoin). Une durée de conservation retirée
de cette section
est une durée que plus personne ne peut vérifier.

36. **Appeler ou écrire depuis un numéro de téléphone (fonctionnalité du cœur du site, PAS un module)** : Comme les
notifications push (règle 23), la section 2.15 concerne une fonctionnalité présente sur toute installation
ScoutMagic, indépendamment de {$modulesText}. Conserve-la TOUJOURS intégralement. Conserve en particulier que l'appel
et le SMS ne passent par aucun serveur ; que suivre « WhatsApp » ou « Signal » transmet le numéro à wa.me ou à
signal.me **par l'appareil de la personne qui choisit de suivre le lien**, jamais par le site, et seulement à ce
moment-là ; et que le lien n'indique pas de quelle page il a été suivi. WhatsApp et Signal ne sont **PAS des
sous-traitants** : ne les place jamais en section 4 ni en section 5.2.
37. **Signature personnelle (fonctionnalité du cœur du site, PAS un module)** : Comme les notifications push (règle
23), la puce « Signature personnelle » des sections 2.1 et 3.1 concerne une fonctionnalité présente sur toute
installation ScoutMagic, indépendamment de {$modulesText}. Conserve-la TOUJOURS intégralement, sans l'édulcorer.
Conserve en particulier : (a) qu'elle est **facultative** et enregistrée par la personne elle-même ; (b) que le site
n'en garde que l'**image**, réencodée en PNG, et **jamais la dynamique du tracé** (vitesse, pression, ordre des
traits), de sorte qu'elle n'est pas une donnée biométrique — ne la présente jamais comme une signature électronique
qualifiée ni comme une donnée biométrique ; (c) qu'elle est **chiffrée au repos**, rattachée au compte et jamais à une
fiche de membre, et que **seul son titulaire** peut la voir, la remplacer, la supprimer ou l'utiliser — aucun
administrateur ne peut la lire ni l'apposer à sa place ; (d) qu'elle n'est apposée sur un document qu'après une
confirmation explicite, document par document ; (e) que sa **base légale est le consentement**, retiré à tout moment
en la supprimant ; (f) qu'elle est effacée à sa suppression, **quand le compte est désactivé** et avec le compte ; (g)
qu'un document déjà signé garde la signature qui y a été incorporée et suit la durée de conservation du module qui
l'a produit (pour Locations, celle des réservations, règle 30), sans être modifié par le remplacement ou la
suppression de la signature ; (h) que le journal d'audit n'en retient que des identifiants et une date, jamais
l'image.
Rappel final — instructions de l'administrateur à intégrer intégralement, point par point (voir règle 18) :
{$userPrompt}

Avant de répondre, vérifie mentalement que chaque point de ces instructions apparaît bien quelque part dans le
document généré, et en particulier que la section 5.2 (transferts hors UE) et la section 4 (sous-traitants) reflètent
bien tout service tiers hors UE mentionné ci-dessus (voir règle 21).

Réponds UNIQUEMENT avec le HTML généré, prêt à l'insertion directe dans la page.
PROMPT;
    }

    /**
     * Get info about the active AI provider for RGPD disclosure
     */
    /**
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

        return $views;
    }

    /**
     * @param list<SubProcessorView> $views
     */
    private function aiProviderInfo(array $views): string
    {
        foreach ($views as $view) {
            if ($view->category === SubProcessorView::CATEGORY_AI) {
                return $view->name;
            }
        }

        return 'Non configuré';
    }

    /**
     * @param list<SubProcessorView> $views
     */
    private function aiModelsInfo(array $views): string
    {
        foreach ($views as $view) {
            if ($view->category === SubProcessorView::CATEGORY_AI) {
                return $view->details ?? 'Non configuré';
            }
        }

        return 'Non configuré';
    }

    /**
     * Get info about the active AI models for RGPD disclosure
     */

    /**
     * Get info about the phone provider for SOS module
     */
    private function getPhoneProviderInfo(): string
    {
        // Check if sos_staff module is active
        if (!in_array('sos_staff', $this->moduleManager->getEnabledModuleIds(), true)) {
            return 'Aucun (module SOS inactif)';
        }

        // Currently only OVH is implemented
        // In the future, check the active provider from sos_provider_credentials table
        return 'OVH Télécom (France, UE)';
    }

    /**
     * Get info about the gallery module's configured storage location(s)
     * for RGPD disclosure — several can coexist (local disk and/or one or
     * more S3 buckets), so this lists every one actually configured
     * instead of assuming a single active backend.
     */
    /**
     * The processors the triage extract crosses, as `support_dashboard`
     * declares them while its triage token is configured (ARCHITECTURE.md
     * §8.49sexies) — name, purpose and state in one sentence for rule 33,
     * or « Non configuré », which that rule reads as "say nothing".
     *
     * @param list<SubProcessorView> $views
     */
    private function issueTriageInfo(array $views): string
    {
        foreach ($views as $view) {
            if ($view->category === SubProcessorView::CATEGORY_ISSUE_TRIAGE) {
                return $view->name . ' — ' . $view->purpose
                    . ($view->details !== null ? ' — ' . $view->details : '');
            }
        }

        return 'Non configuré';
    }

    /**
     * The Meta accounts `social` declares while one is connected —
     * processor and accounts in one sentence for rule 33quater, or « Non
     * configuré », which that rule reads as "say nothing".
     *
     * @param list<SubProcessorView> $views
     */
    private function socialPublishingInfo(array $views): string
    {
        foreach ($views as $view) {
            if ($view->category === SubProcessorView::CATEGORY_SOCIAL_PUBLISHING) {
                return $view->name . ' — ' . $view->purpose
                    . ($view->details !== null ? ' — ' . $view->details : '');
            }
        }

        return 'Non configuré';
    }

    /**
     * The gallery slot, rebuilt from the module's declared views. A
     * declared media-storage sub-processor is by contract an EXTERNAL
     * one, so "no view" from an enabled gallery means every byte stays
     * on the unit's own server — the exact sentence the prompt has
     * always carried for that case.
     *
     * @param list<SubProcessorView> $views
     */
    private function galleryStorageInfo(array $views): string
    {
        if (!in_array('gallery', $this->moduleManager->getEnabledModuleIds(), true)) {
            return 'Aucun (module galerie inactif)';
        }

        $names = [];
        foreach ($views as $view) {
            if ($view->category === SubProcessorView::CATEGORY_MEDIA_STORAGE) {
                $names[] = $view->name;
            }
        }

        if ($names === []) {
            return 'Stockage local (disque du serveur, pas de sous-traitant externe)';
        }

        return implode(' ET ', array_unique($names));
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
