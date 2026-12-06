/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Configuration › RGPD › Politique (core/View/templates/config/rgpd.html.twig,
// chantier RGPD IT-07): one document, no modes. This file wires the two
// things a plain form cannot do —
//
// - « Modifier »: the shared rich-text modal, with this page's own save
//   button grafted on, posting to /config/rgpd/save. A saved text is the
//   unit's text from then on, so the page reloads to say so;
// - « Proposer un brouillon »: the AI draft is written by a scheduled task
//   (Core\View\RgpdGenerationRunner), so the POST only queues it and the
//   page polls for the outcome, with an elapsed-seconds ticker. A finished
//   draft is rendered by the server beside the text in force, so the page
//   reloads to show it — once the editor is closed, never over it. Nothing
//   is published before « Enregistrer », which is a plain form under the
//   draft.
//
// « Réinitialiser », « Enregistrer » / « Abandonner le brouillon » and
// « Confirmer la relecture » are plain forms (confirm.js asks the question),
// and need nothing from here.
//
// Fetches ride the site-wide ScoutMagicApi envelope ({ok, status, data}):
// a non-JSON body (e.g. an HTML error page) comes back as data:null.
(function () {
    var api = window.ScoutMagicApi;
    var escapeHtml = api.escapeHtml;

    var preview = /** @type {HTMLElement|null} */ (document.getElementById('rgpd-current-text'));
    var editBtn = document.getElementById('edit-content-btn');
    var aiPromptCard = document.getElementById('ai-prompt-card');
    var generateBtn = /** @type {HTMLButtonElement|null} */ (document.getElementById('generate-btn'));
    var aiPromptTextarea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById('ai-prompt'));
    var generateStatus = document.getElementById('generate-status');

    /** Reloads the page — the server says what is in force and what waits. */
    function reloadPage() {
        window.location.reload();
    }

    // ── « Modifier » ───────────────────────────────────────────────────

    if (preview && editBtn) {
        // Override the rich-text-field edit button: open the shared modal
        // but do NOT save via the default URL — this page saves below.
        editBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();

            var modalEl = document.getElementById('richTextEditorModal');
            var editorContent = document.getElementById('richTextEditorContent');
            if (!modalEl || !editorContent) return;
            editorContent.innerHTML = preview.innerHTML;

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
        customSaveBtn.textContent = 'Enregistrer';
        customSaveBtn.style.display = 'none';
        customSaveBtn.addEventListener('click', function () {
            var modalEl = document.getElementById('richTextEditorModal');
            var editorContent = document.getElementById('richTextEditorContent');
            var newContent = editorContent.innerHTML;

            // Nothing is painted before the server answers: the preview
            // only ever shows what the server sanitised and STORED. The
            // editor stays open meanwhile, so a refused save loses nothing.
            void api.postJson('/config/rgpd/save', { content: newContent }).then(function (res) {
                if (res.data?.success !== true) {
                    window.ScoutMagicToast.show(res.data?.error || "Erreur lors de l'enregistrement.", { variant: 'error' });
                    return;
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
                // The text is the unit's from now on: the page says
                // so, and offers « Réinitialiser ».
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

    /** @param {string} baseMessage */
    function startGenerationTimer(baseMessage) {
        var seconds = 0;
        if (generationTimer !== null) {
            clearInterval(generationTimer);
        }
        generateStatus.textContent = baseMessage + ' (' + seconds + 's)';
        generationTimer = setInterval(function () {
            seconds += 1;
            generateStatus.textContent = baseMessage + ' (' + seconds + 's)';
        }, 1000);
    }

    function stopGenerationTimer() {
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
     * beside the text in force — so a finished run reloads the page; a
     * failed one says why and frees the button.
     */
    function pollGeneration() {
        return api.getJson('/config/rgpd/generate/status').then(function (res) {
            var data = res.data;

            if (data?.success !== true) {
                stopGenerationTimer();
                generateStatus.innerHTML = generateErrorHtml(res);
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
            generateStatus.innerHTML = generateErrorHtml({ ok: false, status: 0, data: data });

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

    generateBtn.addEventListener('click', function () {
        startGenerationTimer('Brouillon en cours de rédaction');
        generateBtn.disabled = true;

        void api.postJson('/config/rgpd/generate', { prompt: aiPromptTextarea.value.trim() })
            .then(function (res) {
                if (res.data?.success !== true) {
                    stopGenerationTimer();
                    generateStatus.innerHTML = generateErrorHtml(res);
                    generateBtn.disabled = false;

                    return undefined;
                }

                return pollGeneration();
            });
    });
})();
