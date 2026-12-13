<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Config\SettingService;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Module\ModuleManager;
use Core\Privacy\PrivacyPolicyDraftService;
use Core\Privacy\PrivacyPolicyService;
use Core\Security\AuthSession;
use Core\View\RgpdContentService;
use Core\View\RgpdDraftChangedException;
use Core\View\RgpdGenerationRunner;
use Twig\Environment;

/**
 * Configuration › RGPD (chantier RGPD #1672). Every route is `superadmin`.
 *
 * Since IT-07 it is a set of sub-pages joined by one rail
 * (`config/_rgpd_nav.html.twig` → `partials/page_picker.html.twig`); this
 * controller is « Politique »: the one document in force — the living
 * notice, or the unit's own text once it wrote one —, « Réinitialiser »,
 * the delegate, and the one draft (issue #1756).
 *
 * **Nothing is public before « Publier ».** « Modifier » → « Enregistrer »
 * and « Proposer un brouillon » both write the same draft
 * (Core\Privacy\PrivacyPolicyDraftService); « Publier » makes exactly the
 * draft the page showed public and consumes it in the same transaction;
 * « Abandonner » drops it. Each of the three names the draft by its token,
 * checked here against the server's own copy, never taken from the form's.
 * « Réinitialiser » stays what it was — an explicit, confirmed return to
 * the living notice — and leaves a draft in progress where it is.
 */
class RgpdConfigController extends AbstractController
{
    /** Long enough for a name, an address, a phone and an e-mail. */
    public const DPO_MAX_LENGTH = 500;

    /** Where every form of « Politique » comes back to. */
    private const PAGE = '/config/rgpd';

    public function __construct(
        protected Environment $twig,
        private RgpdContentService $rgpdContentService,
        private SettingService $settingService,
        private ModuleManager $moduleManager,
        private JournalService $journalService,
        /**
         * The one reading of the text in force (chantier RGPD, IT-06): the
         * page shows what /rgpd publishes, by construction — and the one
         * writer of the unit's text (IT-07).
         */
        private PrivacyPolicyService $privacyPolicy,
        /** The one draft: written by « Modifier » and the AI, published by « Publier ». */
        private PrivacyPolicyDraftService $drafts,
        /**
         * Where the generation actually happens — a scheduled task, not
         * this request. Null on an installation with no scheduler wired,
         * which answers « indisponible » rather than silently going back
         * to a call that times out.
         */
        private ?RgpdGenerationRunner $generationRunner = null
    ) {
    }

    /**
     * GET /config/rgpd — « Politique »
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        // One read: the text and whether it is the unit's come together.
        $policy = $this->privacyPolicy->currentText();

        // Real availability, not just "the module is installed": an enabled
        // llm_connector with no provider configured (or no model on the
        // CAPABLE tier this document is generated on) used to still show the
        // "Générer" button, and only fail after the click.
        $llmAvailable = $this->rgpdContentService->isAvailable();
        // A proposal left by the runner of before issue #1756 is shown as
        // the draft it is, not lost with the upgrade.
        $this->generationRunner?->adoptPendingDraft();
        $draft = $this->drafts->current();

        return $this->render('config/rgpd.html.twig', [
            'current_content' => $policy['html'],
            'unit_text' => $policy['unitText'],
            // The living notice, read-only, beside a unit text: what the
            // review compares that text with. Never the text in force,
            // which stays `current_content`.
            'notice_content' => $policy['unitText'] ? $this->rgpdContentService->getDefaultContent() : null,
            'review_reason' => $policy['unitText'] ? $this->privacyPolicy->reviewReason() : null,
            'prompt' => (string) $this->settingService->get(RgpdGenerationRunner::PROMPT_SETTING_KEY, null, ''),
            'llm_available' => $llmAvailable,
            'draft' => $draft,
            'draft_word_ceiling' => RgpdContentService::DRAFT_WORD_CEILING,
            'dpo_contact' => (string) $this->settingService->get(RgpdContentService::DPO_SETTING, null, ''),
            // Rendered rather than fetched: the generation runs in a
            // scheduled task and outlives by minutes the request that
            // asked for it, so the page has to be RIGHT on first paint —
            // a reload mid-run picks the ticker back up instead of
            // showing an idle button beside a job in flight.
            'generation_running' => $this->generationRunner?->isRunning() ?? false,
        ]);
    }

    /**
     * POST /config/rgpd/save — « Enregistrer » in the editor: the draft, and
     * only the draft (issue #1756). Opened on the text in force it starts
     * one; opened on a draft — the AI's included — it replaces that very
     * draft, named by the token the page was given. Nothing is published:
     * /rgpd, its versions and the sign-in acknowledgement go on reading the
     * text in force until « Publier ».
     *
     * @param array<string, string> $params
     */
    public function save(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        if (($guard = $this->guardCsrfJson($request, (string) ($data['_csrf_token'] ?? ''))) !== null) {
            return $guard;
        }

        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->json(['success' => false, 'error' => 'Non authentifié.'], 403);
        }

        try {
            $stored = $this->drafts->save(
                (string) ($data['content'] ?? ''),
                is_string($data['draft_token'] ?? null) ? $data['draft_token'] : '',
                $userId
            );
        } catch (\InvalidArgumentException) {
            return $this->json([
                'success' => false,
                'error' => 'Le texte est vide : rien n\'a été enregistré. Pour revenir à la notice remplie par le '
                    . 'site, utilisez « Réinitialiser ».',
            ], 400);
        } catch (RgpdDraftChangedException) {
            // The editor keeps what was typed: the page says what to do,
            // and nothing newer is overwritten.
            return $this->json([
                'success' => false,
                'error' => 'Le brouillon a changé depuis l\'ouverture de l\'éditeur (autre onglet, autre '
                    . 'personne ou proposition de l\'IA) : rien n\'a été enregistré. Copiez votre texte, '
                    . 'rechargez la page et relisez le brouillon affiché.',
            ], 409);
        }

        $this->journalService->log(
            'core',
            'rgpd_draft_saved',
            'info',
            'Brouillon de politique de protection des données enregistré (non publié)',
            ['origin' => $stored['origin']],
            $userId
        );

        // `content` is what was STORED, which the sanitizer may have
        // pruned; `draft_token` names it for the next save. See
        // Core\View\EditableContentService::set() and issue #306.
        return $this->json(['success' => true, 'content' => $stored['content'], 'draft_token' => $stored['token']]);
    }

    /**
     * POST /config/rgpd/reset — the unit's text goes, and the living notice
     * is in force again. One write.
     *
     * @param array<string, string> $params
     */
    public function reset(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE)) !== null) {
            return $guard;
        }
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect(self::PAGE);
        }

        if ($this->privacyPolicy->resetToNotice($userId)) {
            $this->journalService->log(
                'core',
                'rgpd_content_reset',
                'info',
                'Politique de protection des données revenue à la notice remplie par le site',
                [],
                $userId
            );
            FlashMessage::set(
                'success',
                'Le texte de l\'unité est supprimé : la notice remplie par le site est publiée.'
            );
        } else {
            FlashMessage::set('warning', 'La notice remplie par le site est déjà publiée.');
        }

        return $this->redirect(self::PAGE);
    }

    /**
     * POST /config/rgpd/review — « Confirmer la relecture »: the unit's text
     * stays as it is, and the facts of today become the ones it was
     * reviewed against, which ends the attention point.
     *
     * @param array<string, string> $params
     */
    public function review(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE)) !== null) {
            return $guard;
        }

        if ($this->privacyPolicy->markReviewed()) {
            $this->journalService->log(
                'core',
                'rgpd_policy_reviewed',
                'info',
                'Politique de protection des données relue face aux faits déclarés par le site',
                [],
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Relecture enregistrée.');
        } elseif ($this->privacyPolicy->currentText()['unitText']) {
            // The unit's text is still in force: the facts could not be
            // read whole just now (a module did not answer), and a review
            // against them would record facts nobody saw.
            FlashMessage::set(
                'warning',
                'La relecture n\'est pas enregistrée : le site ne parvient pas à lire tous les faits déclarés '
                    . 'pour l\'instant (un module ne répond pas). Le texte de l\'unité reste publié. '
                    . 'Réessayez plus tard.'
            );
        } else {
            FlashMessage::set(
                'warning',
                'Il n\'y a rien à relire : la notice remplie par le site suit les faits d\'elle-même.'
            );
        }

        return $this->redirect(self::PAGE);
    }

    /**
     * POST /config/rgpd/draft/publish — « Publier »: the draft the page
     * showed — named by its token, read from the server and never from the
     * form — becomes the unit's text, archived with its origin (`ai` for an
     * AI draft nobody corrected, `edit` otherwise), and is consumed in the
     * same transaction: a newer draft cannot be published in its place, nor
     * the same one twice, and a failure leaves both the text in force and
     * the draft as they were.
     *
     * @param array<string, string> $params
     */
    public function publishDraft(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE)) !== null) {
            return $guard;
        }
        $userId = AuthSession::getUserAccountId();
        $draft = $this->drafts->current();
        $token = (string) $request->getBody('draft_token', '');
        if ($userId === null || $draft === null || !hash_equals($draft['token'], $token)) {
            FlashMessage::set(
                'error',
                'Ce brouillon n\'est plus celui affiché : rien n\'a été publié. Relisez le brouillon affiché.'
            );

            return $this->redirect(self::PAGE);
        }

        $origin = PrivacyPolicyDraftService::versionOrigin($draft['origin']);
        try {
            $this->privacyPolicy->saveUnitText(
                $draft['content'],
                $origin,
                $userId,
                function () use ($token): void {
                    if (!$this->drafts->consume($token)) {
                        throw new RgpdDraftChangedException('The draft changed while it was being published.');
                    }
                }
            );
        } catch (\InvalidArgumentException | RgpdDraftChangedException) {
            // Only these two: the draft is gone or empty. A database
            // failure is no « changed meanwhile » and reaches the caller.
            FlashMessage::set(
                'error',
                'Ce brouillon n\'a pas pu être publié : il a changé entre-temps, ou il est vide. '
                    . 'Rien n\'a été modifié.'
            );

            return $this->redirect(self::PAGE);
        }

        $this->journalService->log(
            'core',
            'rgpd_content_updated',
            'info',
            'Politique de protection des données publiée (brouillon relu)',
            ['origin' => $origin, 'draft_origin' => $draft['origin']],
            $userId
        );
        FlashMessage::set(
            'success',
            'Brouillon publié : il est désormais la politique de protection des données de l\'unité.'
        );

        return $this->redirect(self::PAGE);
    }

    /**
     * POST /config/rgpd/draft/discard — « Abandonner »: nothing is
     * published, the draft named by its token leaves the page — and only
     * that one: a draft changed since the page was shown stays.
     *
     * @param array<string, string> $params
     */
    public function discardDraft(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE)) !== null) {
            return $guard;
        }

        if ($this->drafts->consume((string) $request->getBody('draft_token', ''))) {
            $this->journalService->log(
                'core',
                'rgpd_draft_discarded',
                'info',
                'Brouillon de politique RGPD abandonné',
                [],
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Brouillon abandonné. La politique publiée n\'a pas changé.');
        } else {
            FlashMessage::set(
                'error',
                'Ce brouillon n\'est plus celui affiché : rien n\'a été abandonné. Relisez le brouillon affiché.'
            );
        }

        return $this->redirect(self::PAGE);
    }

    /**
     * POST /config/rgpd/dpo — the data protection officer's details, or
     * none. Optional and empty by default: the notice names a delegate only
     * when the unit designated one, and says nothing otherwise.
     *
     * @param array<string, string> $params
     */
    public function saveDpo(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/config/rgpd')) !== null) {
            return $guard;
        }

        $value = trim((string) $request->getBody('dpo_contact', ''));
        if (mb_strlen($value) > self::DPO_MAX_LENGTH) {
            FlashMessage::set(
                'error',
                'Les coordonnées du délégué ne peuvent dépasser ' . self::DPO_MAX_LENGTH . ' caractères.'
            );

            return $this->redirect('/config/rgpd');
        }

        $this->settingService->setInternal(RgpdContentService::DPO_SETTING, $value);
        $this->journalService->log(
            'core',
            'rgpd_dpo_updated',
            'info',
            $value === ''
                ? 'Délégué à la protection des données retiré de la notice'
                : 'Délégué à la protection des données enregistré',
            ['designated' => $value !== ''],
            AuthSession::getUserAccountId()
        );
        FlashMessage::set(
            'success',
            $value === '' ? 'Délégué retiré : la notice n\'en parle plus.' : 'Délégué enregistré.'
        );

        return $this->redirect('/config/rgpd');
    }

    /**
     * POST /config/rgpd/generate — **queue** the generation of a draft; the
     * page polls generateStatus() for the outcome, and shows the draft in
     * the document's box. Nothing is published here.
     *
     * A draft already there is replaced only when the request says so by
     * naming it (`replace_draft_token`, after the page asked): never
     * silently, and never a draft changed since the question was asked.
     * The run itself replaces that draft or nothing
     * (Core\View\RgpdGenerationRunner).
     *
     * It used to generate inside this request, and the request is where
     * it broke: the system prompt then carried the whole 135 KB reference
     * document, the model was asked for a ten-section HTML document across
     * up to three sequential calls, and the provider timeout of ninety
     * seconds cut it every time — « Échec de génération : Timeout lors de
     * l'appel au fournisseur IA » on a call that had not failed so much
     * as not finished. Raising the number only moves the wall: a shared
     * host's front-end proxy cuts long before a model finishes writing
     * ten sections. So it goes where every other multi-minute job of this
     * site goes (see Core\View\RgpdGenerationRunner).
     *
     * @param array<string, string> $params
     */
    public function generate(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        if (($guard = $this->guardCsrfJson($request, (string) ($data['_csrf_token'] ?? ''))) !== null) {
            return $guard;
        }

        $prompt = (string) ($data['prompt'] ?? '');
        $userId = AuthSession::getUserAccountId();

        if ($userId === null) {
            return $this->json(['success' => false, 'error' => 'Non authentifié.'], 403);
        }

        if (!in_array('llm_connector', $this->moduleManager->getEnabledModuleIds(), true)) {
            return $this->json(['success' => false, 'error' => 'Module IA non activé.'], 400);
        }

        if (!$this->rgpdContentService->isAvailable()) {
            return $this->json([
                'success' => false,
                'error' => "Aucun fournisseur IA utilisable n'est configuré pour la génération de ce document.",
            ], 400);
        }

        if ($this->generationRunner === null) {
            return $this->json([
                'success' => false,
                'error' => "La génération en arrière-plan n'est pas disponible sur cette installation.",
            ], 503);
        }

        $currentDraft = $this->drafts->currentToken();
        $replacing = is_string($data['replace_draft_token'] ?? null) ? $data['replace_draft_token'] : '';
        if ($currentDraft !== '' && !hash_equals($currentDraft, $replacing)) {
            return $this->json([
                'success' => false,
                'error' => 'Un brouillon non publié existe déjà, ou il a changé : rien n\'a été demandé. Rechargez '
                    . 'la page, et confirmez son remplacement si vous voulez une nouvelle proposition.',
                'draft_exists' => true,
            ], 409);
        }

        if (!$this->generationRunner->scheduleBackgroundRun($prompt, $userId, $currentDraft)) {
            return $this->json([
                'success' => false,
                'error' => 'Une génération est déjà en cours. Attendez qu\'elle se termine.',
            ], 409);
        }

        $this->journalService->log(
            'core',
            'rgpd_generation_queued',
            'info',
            'Brouillon de politique RGPD demandé à l\'IA',
            ['prompt_length' => strlen($prompt)],
            $userId
        );

        return $this->json(['success' => true, 'queued' => true]);
    }

    /**
     * GET /config/rgpd/generate/status — « où en est-elle ? ».
     *
     * The generation runs on the next cron pass, so the page has to be
     * able to say « en cours » across a reload and a closed laptop alike:
     * the state is in the settings table, never in the session that
     * asked.
     *
     * @param array<string, string> $params
     */
    public function generateStatus(Request $request, array $params): Response
    {
        if ($this->generationRunner === null) {
            return $this->json(['success' => true, 'running' => false, 'status' => 'idle']);
        }

        return $this->json(['success' => true] + $this->generationRunner->status());
    }
}
