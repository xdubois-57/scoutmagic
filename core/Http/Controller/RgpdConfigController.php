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
use Core\Privacy\Policy\PrivacyPolicyVersion;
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
 * notice, or the unit's own text once it wrote one —, « Modifier »,
 * « Réinitialiser », the AI draft shown beside the text, and the delegate.
 * There are no modes any more.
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
        $draft = $this->generationRunner?->draft();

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
     * POST /config/rgpd/save — the unit's text, written by hand in the
     * editor. It becomes the text in force at once, and stops being the
     * living notice.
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
            $stored = $this->privacyPolicy->saveUnitText(
                (string) ($data['content'] ?? ''),
                PrivacyPolicyVersion::ORIGIN_EDIT,
                $userId
            );
        } catch (\InvalidArgumentException) {
            return $this->json([
                'success' => false,
                'error' => 'Le texte est vide. Pour revenir à la notice remplie par le site, '
                    . 'utilisez « Réinitialiser ».',
            ], 400);
        }

        $this->journalService->log(
            'core',
            'rgpd_content_updated',
            'info',
            'Politique de protection des données enregistrée (texte de l\'unité)',
            ['origin' => PrivacyPolicyVersion::ORIGIN_EDIT],
            $userId
        );

        // `content` is what was STORED, which the sanitizer may have
        // pruned; the page repaints its preview with it. See
        // Core\View\EditableContentService::set() and issue #306.
        return $this->json(['success' => true, 'content' => $stored]);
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
     * POST /config/rgpd/draft/save — « Enregistrer » under the AI draft. The
     * draft the page showed — named by its token, read from the server and
     * never from the form — becomes the unit's text, archived with the
     * origin `ai`, and is consumed in the same transaction: a newer draft
     * cannot be published in its place, nor the same one twice.
     *
     * @param array<string, string> $params
     */
    public function saveDraft(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE)) !== null) {
            return $guard;
        }
        $userId = AuthSession::getUserAccountId();
        $runner = $this->generationRunner;
        $draft = $runner?->draft();
        $token = (string) $request->getBody('draft_token', '');
        if ($userId === null || $runner === null || $draft === null || !hash_equals($draft['token'], $token)) {
            FlashMessage::set(
                'error',
                'Ce brouillon n\'est plus celui proposé : rien n\'a été publié. Relisez le brouillon affiché.'
            );

            return $this->redirect(self::PAGE);
        }

        try {
            $this->privacyPolicy->saveUnitText(
                $draft['content'],
                PrivacyPolicyVersion::ORIGIN_AI,
                $userId,
                static function () use ($runner, $token): void {
                    if (!$runner->consumeDraft($token)) {
                        throw new RgpdDraftChangedException('The AI draft changed while it was being saved.');
                    }
                }
            );
        } catch (\InvalidArgumentException | RgpdDraftChangedException) {
            // Only these two: the draft is gone or empty. A database
            // failure is no « changed meanwhile » and surfaces as in save().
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
            'Politique de protection des données enregistrée (brouillon proposé par l\'IA)',
            ['origin' => PrivacyPolicyVersion::ORIGIN_AI],
            $userId
        );
        FlashMessage::set(
            'success',
            'Brouillon enregistré : il est désormais la politique publiée, et le texte de l\'unité.'
        );

        return $this->redirect(self::PAGE);
    }

    /**
     * POST /config/rgpd/draft/discard — « Abandonner le brouillon »: nothing
     * is published, the draft leaves the page.
     *
     * @param array<string, string> $params
     */
    public function discardDraft(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE)) !== null) {
            return $guard;
        }

        if ($this->generationRunner?->consumeDraft((string) $request->getBody('draft_token', '')) === true) {
            $this->journalService->log(
                'core',
                'rgpd_draft_discarded',
                'info',
                'Brouillon de politique RGPD proposé par l\'IA abandonné',
                [],
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Brouillon abandonné. La politique publiée n\'a pas changé.');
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
     * page polls generateStatus() for the outcome, and shows the draft
     * beside the text in force. Nothing is published here.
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

        if (!$this->generationRunner->scheduleBackgroundRun($prompt, $userId)) {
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
