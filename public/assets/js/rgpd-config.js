/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Configuration › RGPD › Politique (core/View/templates/config/rgpd.html.twig,
// chantier RGPD IT-07, issue #1756): one document box — the draft when there
// is one, the text in force otherwise — and nothing public before
// « Publier ». This file wires the two things a plain form cannot do —
//
// - « Modifier »: the shared rich-text modal, opened on the document the box
//   shows, with this page's own « Enregistrer le brouillon » grafted on,
//   posting to /config/rgpd/save with the token of the draft it replaces
//   ('' for none). That saves the DRAFT, never the policy; the page then
//   reloads to show it with « Publier » and « Abandonner » above it. A
//   refused save keeps the editor open with what was typed;
// - « Proposer un brouillon »: the AI draft is written by a scheduled task
//   (Core\View\RgpdGenerationRunner), so the POST only queues it and the
//   page polls for the outcome, with an elapsed-seconds ticker. Over an
//   existing draft it asks first, and names the draft it replaces. A
//   finished draft is rendered by the server in the box, so the page
//   reloads to show it — once the editor is closed, never over it.
//
// « Publier », « Abandonner », « Réinitialiser » and « Confirmer la
// relecture » are plain forms (confirm.js asks the question), and need
// nothing from here.
//
// Fetches ride the site-wide ScoutMagicApi envelope ({ok, status, data}):
// a non-JSON body (e.g. an HTML error page) comes back as data:null.
(function () {
    var api = window.ScoutMagicApi;
    var escapeHtml = api.escapeHtml;

    var preview = /** @type {HTMLElement|null} */ (document.getElementById('rgpd-current-text'));
    var editBtn = document.getElementById('edit-content-btn');
    var documentBox = /** @type {HTMLElement|null} */ (document.getElementById('rgpd-document'));

    /** The token of the draft the box shows, '' when it shows the text in force. */
    function draftToken() {
        return documentBox?.dataset.draftToken ?? '';
    }
    var aiPromptCard = document.getElementById('ai-prompt-card');
    var generateBtn = /** @type {HTMLButtonElement|null} */ (document.getElementById('generate-btn'));
    var aiPromptTextarea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById('ai-prompt'));
    var generateStatus = document.getElementById('generate-status');
    // In the card's summary, so a run in flight stays visible while the
    // card is folded (issue #1838).
    var busyBadge = document.getElementById('ai-prompt-busy');

    /** Reloads the page — the server says what is in force and what waits. */
    function reloadPage() {
        window.location.reload();
    }

    // ── « Modifier » ───────────────────────────────────────────────────

    if (preview && editBtn) {
        // Opens the shared modal on the document the box shows — the
        // draft, or the text in force — and saves through this page's own
        // button below, never the modal's default URL.
        editBtn.addEventListener('click', function (e) {
            e.preventDefault();

            var modalEl = document.getElementById('richTextEditorModal');
            var editorContent = document.getElementById('richTextEditorContent');
            if (!modalEl || !editorContent) return;
            // Canonical on opening, what the server accepted kept — tables
            // included (issue #1756) —, as in editable.js (issue #844).
            editorContent.replaceChildren(
                window.ScoutMagicRichText.canonicalFragment(preview.innerHTML, { stored: true })
            );

            var defaultSaveBtn = document.getElementById('richTextEditorSave');
            var customBtn = document.getElementById('rgpd-modal-save');
            if (defaultSaveBtn) defaultSaveBtn.style.display = 'none';
            if (customBtn) customBtn.style.display = 'inline-block';

            var modal = window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(modalEl) : null;
            if (modal) modal.show();
        });

        var customSaveBtn = document.createElement('button');
        customSaveBtn.id = 'rgpd-modal-save';
        customSaveBtn.type = 'button';
        customSaveBtn.className = 'btn btn-primary';
        // « Enregistrer » here saves the draft and nothing else (issue
        // #1756): the label says so, and publishing has its own button.
        customSaveBtn.textContent = 'Enregistrer le brouillon';
        customSaveBtn.style.display = 'none';
        customSaveBtn.addEventListener('click', function () {
            var modalEl = document.getElementById('richTextEditorModal');
            var editorContent = document.getElementById('richTextEditorContent');
            // Canonical on the way out, as in editable.js (issue #844).
            var newContent = window.ScoutMagicRichText.canonicalHtml(editorContent.innerHTML, { stored: true });

            // Nothing is painted before the server answers: the preview
            // only ever shows what the server sanitised and STORED. The
            // editor stays open meanwhile, so a refused save — a draft
            // changed elsewhere included — loses nothing.
            customSaveBtn.disabled = true;
            void api.postJson('/config/rgpd/save', { content: newContent, draft_token: draftToken() }).then(function (res) {
                customSaveBtn.disabled = false;
                if (res.data?.success !== true) {
                    window.ScoutMagicToast.show(res.data?.error || "Erreur lors de l'enregistrement.", { variant: 'error' });
                    return;
                }
                if (documentBox && typeof res.data.draft_token === 'string') {
                    documentBox.dataset.draftToken = res.data.draft_token;
                }
                // Repaint with what the server STORED: the sanitiser
                // prunes markup a browser leaves behind (issue #306).
                if (typeof res.data.content === 'string') {
                    preview.innerHTML = res.data.content;
                }
                var modal = window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(modalEl) : null;
                if (modal) modal.hide();
                // Restore the modal's own Save button for whoever opens it next.
                var defaultSaveBtn = document.getElementById('richTextEditorSave');
                if (defaultSaveBtn) defaultSaveBtn.style.display = 'inline-block';
                customSaveBtn.style.display = 'none';
                // A draft now: the page shows it with « Publier » and
                // « Abandonner » above it.
                reloadPage();
            });
        });

        var defaultSave = document.getElementById('richTextEditorSave');
        if (defaultSave?.parentNode) {
            defaultSave.parentNode.insertBefore(customSaveBtn, defaultSave);
        }
    }

    // ── « Proposer un brouillon » ──────────────────────────────────────

    if (!aiPromptCard || !generateBtn || !aiPromptTextarea || !generateStatus) return;

    var generationTimer = null;

    /** @param {boolean} busy */
    function showBusy(busy) {
        busyBadge?.classList.toggle('d-none', !busy);
    }

    /**
     * Opens the folded card: an error line written into a closed card
     * would go unseen.
     */
    function openCard() {
        aiPromptCard.setAttribute('open', '');
    }

    /**
     * The error line for one envelope result — the server's own error when
     * it answered JSON, a generic invalid-response line when it did not.
     *
     * @param {{ok: boolean, status: number, data: any}} res
     * @returns {string}
     */
    function generateErrorHtml(res) {
        var message = res.data?.error
            ? escapeHtml(res.data.error)
            : 'Erreur : réponse serveur invalide.';
        return '<span class="text-danger"><i class="bi bi-exclamation-circle"></i> ' + message + '</span>';
    }

    /**
     * Writes the error line and opens the card, so it is seen.
     *
     * @param {{ok: boolean, status: number, data: any}} res
     */
    function showGenerationError(res) {
        generateStatus.innerHTML = generateErrorHtml(res);
        openCard();
    }

    /** @param {string} baseMessage */
    function startGenerationTimer(baseMessage) {
        var seconds = 0;
        if (generationTimer !== null) {
            clearInterval(generationTimer);
        }
        showBusy(true);
        generateStatus.textContent = baseMessage + ' (' + seconds + 's)';
        generationTimer = setInterval(function () {
            seconds += 1;
            generateStatus.textContent = baseMessage + ' (' + seconds + 's)';
        }, 1000);
    }

    function stopGenerationTimer() {
        showBusy(false);
        if (generationTimer !== null) {
            clearInterval(generationTimer);
            generationTimer = null;
        }
    }

    /**
     * Shows a finished draft — by reloading, since the server renders it —
     * but never over the editor: a superadmin may be writing in it while
     * the run finishes, and a reload would throw that away. The reload then
     * waits for the editor to close (a save reloads by itself).
     */
    function reloadWhenNoEditorIsOpen() {
        var modalEl = document.getElementById('richTextEditorModal');
        if (!modalEl?.classList.contains('show')) {
            generateStatus.textContent = 'Brouillon prêt : affichage…';
            reloadPage();
            return;
        }
        generateStatus.textContent = "Brouillon prêt : il s'affichera à la fermeture de l'éditeur.";
        modalEl.addEventListener('hidden.bs.modal', reloadPage, { once: true });
    }

    /** How often the page asks whether the background run has finished. */
    var POLL_INTERVAL_MS = 3000;

    /**
     * Waits for the queued run to finish. A draft is shown by the server,
     * in the document's box — so a finished run reloads the page; a failed
     * one says why and frees the button.
     */
    function pollGeneration() {
        return api.getJson('/config/rgpd/generate/status').then(function (res) {
            var data = res.data;

            if (data?.success !== true) {
                stopGenerationTimer();
                showGenerationError(res);
                generateBtn.disabled = false;
                return undefined;
            }

            if (data.running === true) {
                return new Promise(function (resolve) {
                    setTimeout(function () { resolve(pollGeneration()); }, POLL_INTERVAL_MS);
                });
            }

            stopGenerationTimer();

            if (data.status === 'done') {
                reloadWhenNoEditorIsOpen();
                return undefined;
            }

            generateBtn.disabled = false;
            showGenerationError({ ok: false, status: 0, data: data });

            return undefined;
        });
    }

    // A run queued before this page was opened — or before it was reloaded
    // — is still a run: pick its ticker back up rather than showing an idle
    // button beside a job in flight. Read off the server-rendered attribute,
    // so the page is right on its first paint.
    if (aiPromptCard.dataset.generationRunning === '1') {
        generateBtn.disabled = true;
        startGenerationTimer('Brouillon en cours de rédaction');
        void pollGeneration();
    }

    /**
     * Whether to go on: always without a draft; over one, only once the
     * superadmin said to replace it (issue #1756) — never silently.
     *
     * @returns {Promise<boolean>}
     */
    function replacingIsConfirmed() {
        if (draftToken() === '') {
            return Promise.resolve(true);
        }
        return window.ScoutMagicConfirm.ask({
            title: 'Remplacer le brouillon ?',
            message: 'Un brouillon non publié existe déjà. La nouvelle proposition de l\'IA le remplacera, '
                + 'avec les modifications que vous y avez faites. La politique publiée ne change pas.',
            confirmLabel: 'Remplacer le brouillon'
        });
    }

    generateBtn.addEventListener('click', function () {
        // Disabled at once, before the question: a second click while it is
        // asked must not queue a second run.
        generateBtn.disabled = true;
        void replacingIsConfirmed().then(function (confirmed) {
            if (confirmed) {
                queueGeneration();
                return;
            }
            generateBtn.disabled = false;
        });
    });

    function queueGeneration() {
        startGenerationTimer('Brouillon en cours de rédaction');
        generateBtn.disabled = true;

        /** @type {Record<string, string>} */
        var body = { prompt: aiPromptTextarea.value.trim() };
        if (draftToken() !== '') {
            body.replace_draft_token = draftToken();
        }

        void api.postJson('/config/rgpd/generate', body)
            .then(function (res) {
                if (res.data?.success !== true) {
                    stopGenerationTimer();
                    showGenerationError(res);
                    generateBtn.disabled = false;

                    return undefined;
                }

                return pollGeneration();
            });
    }
})();
