/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The composition page of one email (modules/mass_mail/views/compose
// .html.twig).
//
// The page itself is ordinary forms: saving, adding an attachment,
// changing status and sending a test are POSTs that redirect, and they
// work with this file absent. What is left here is the four things a
// server round-trip cannot do without losing what the chief is typing:
//
//   1. showing/hiding the mail-merge zone and the scout-year block as the
//      list type changes, and the sentence saying what the years change
//      for a custom list holding contact groups;
//   2. importing the .xlsx (a multipart POST answering JSON) without
//      leaving the page and dropping the half-written body — the drop
//      zone itself is the site's shared one (drop-zone.js);
//   3. inserting a {{Colonne}} token where the caret is — in the subject
//      or in the rich-text surface;
//   4. the per-recipient preview in test mode, and the recipient count in
//      the send confirmation, both asked at the moment of the click
//      because both are live.
//
// In test mode a publipostage no longer renders its composition at all
// (compose.html.twig), so this file runs on a page with no
// #mm-compose-form in it: every block below already guards on the element
// it needs, and the entry guard checks the page's data island only.
//
// Fetches ride the site-wide ScoutMagicApi envelope ({ok, status, data});
// the audience upload keeps a raw fetch(FormData) since the JSON toolbox
// deliberately owns JSON bodies only.
(function () {
    const DATA = window.ScoutMagicApi ? window.ScoutMagicApi.pageData('mass-mail-compose-data') : null;
    if (!DATA) return;

    const api = window.ScoutMagicApi;
    const escapeHtml = api.escapeHtml;

    /**
     * @param {string} id
     * @returns {HTMLElement|null}
     */
    function el(id) { return document.getElementById(id); }

    /** @type {number} the audience row the preview is showing */
    let mergeOffset = 0;
    /** @type {'subject'|'body'} where an inserted variable lands */
    let insertTarget = 'body';

    // ---------------------------------------------------------------
    // 1. The list type reshapes the form.
    // ---------------------------------------------------------------
    const listSelect = /** @type {HTMLSelectElement|null} */ (el('mm-list'));

    /** @returns {string} */
    function currentListType() {
        if (!listSelect) return '';
        const option = listSelect.selectedOptions[0];
        return option ? (option.dataset.listType || '') : '';
    }

    /**
     * Three list types answer the "which year?" question themselves, so
     * the year checkboxes make no sense for any of them — and each puts a
     * note in their place, since a block that comes and goes with nothing
     * said reads as a bug rather than as a rule. « Anciens » is the
     * strongest of the three: every former member is reached at the
     * address of THEIR OWN last active year, so there is not one year to
     * pick for the list at all.
     */
    function updateListTypeUi() {
        const listType = currentListType();
        const isMerge = listType === 'mail_merge';
        const isExternal = listType === 'external';
        const isFormer = listType === 'default_former_members';
        toggle('mm-merge-zone', !isMerge);
        toggle('mm-merge-list-note', !isMerge);
        toggle('mm-external-list-note', !isExternal);
        toggle('mm-former-list-note', !isFormer);
        toggle('mm-scout-year-zone', isMerge || isExternal || isFormer);
        updateCustomListYearNote();
    }

    /**
     * The years chosen on the email apply to a custom list's member
     * groups only; its contact groups are always included. Said under
     * the year checkboxes whenever it matters — a list with contact
     * groups — and nothing for one with member groups only, which
     * behaves like a default list (chantier #729 §2.5). The option's
     * data-member-groups / data-contact-groups come from the server
     * (MassMailController::buildListOptions()); every other list carries
     * "0" for both, so choosing one hides both sentences again.
     */
    function updateCustomListYearNote() {
        const option = listSelect ? listSelect.selectedOptions[0] : null;
        const members = !!option && option.dataset.memberGroups === '1';
        const contacts = !!option && option.dataset.contactGroups === '1';
        toggle('mm-custom-list-mixed-note', !(members && contacts));
        toggle('mm-custom-list-contacts-note', !(contacts && !members));
    }

    /**
     * @param {string} id
     * @param {boolean} hidden
     */
    function toggle(id, hidden) {
        const node = el(id);
        if (node) node.classList.toggle('d-none', hidden);
    }

    if (listSelect) listSelect.addEventListener('change', updateListTypeUi);

    // ---------------------------------------------------------------
    // The future-year warning. Its text comes from the server, because
    // which of the two wordings applies depends on whether the
    // registration module is enabled — a browser guessing at that would
    // be a second answer to a question the server already answered.
    // ---------------------------------------------------------------
    /** @returns {HTMLInputElement[]} */
    function yearCheckboxes() {
        return Array.from(/** @type {NodeListOf<HTMLInputElement>} */ (
            document.querySelectorAll('#mm-scout-year-group .mm-year-checkbox')
        ));
    }

    function updateFutureYearWarning() {
        const box = el('mm-future-year-warning');
        if (!box) return;
        const warnings = yearCheckboxes()
            .filter((cb) => cb.checked && (cb.dataset.warning || '') !== '')
            .map((cb) => cb.dataset.warning);
        box.textContent = warnings.join(' ');
        box.classList.toggle('d-none', warnings.length === 0);
    }

    const yearGroup = el('mm-scout-year-group');
    if (yearGroup) {
        yearGroup.addEventListener('change', updateFutureYearWarning);
    }

    // ---------------------------------------------------------------
    // 2. The .xlsx import — in place, so a half-written body survives it.
    // ---------------------------------------------------------------
    const dropZone = el('mm-merge-drop-zone');
    const fileInput = /** @type {HTMLInputElement|null} */ (el('mm-merge-file'));
    if (dropZone && fileInput && window.ScoutMagicDropZone) {
        // The site's shared drop behaviour, not a fourth hand-written copy
        // of the same four drag listeners (public/assets/js/drop-zone.js).
        // The import fires as soon as a file arrives — dropped or picked —
        // rather than behind a second « Importer » click: there is exactly
        // one thing to do with an .xlsx here.
        window.ScoutMagicDropZone.bind(dropZone, (files) => {
            if (files.length) void importAudience(files[0]);
        }, { input: fileInput });
    }

    /** @param {File} file */
    async function importAudience(file) {
        setText('mm-merge-chosen', 'Import de « ' + file.name + ' » en cours…');

        const formData = new FormData();
        formData.append('file', file);
        formData.append('_csrf_token', api.csrfToken());

        const res = await fetch('/mass-mail/audiences', { method: 'POST', body: formData }).catch(() => null);
        if (!res) {
            // Never reached the server: the file is not at fault, so not
            // the refused-file box — the status line says what happened.
            setText('mm-merge-chosen', 'Erreur réseau : « ' + file.name + ' » n\'a pas été importé.');
            return;
        }
        const data = await res.json().catch(() => null);
        setText('mm-merge-chosen', '');
        if (!data?.success) {
            showMergeError(data?.errors || [data?.error || 'Erreur.']);
            return;
        }
        showMergeError([]);
        if (fileInput) fileInput.value = '';
        renderAudience(data.audience);
        showMergeWarnings(data.warnings || []);
        await loadAudienceSample(data.audience.id);
    }

    const replaceBtn = el('mm-merge-replace-btn');
    if (replaceBtn) {
        replaceBtn.addEventListener('click', () => {
            // Back to the upload state — the current audience stays
            // attached until a new import actually succeeds.
            toggle('mm-merge-upload-state', false);
            toggle('mm-merge-info-state', true);
        });
    }

    /**
     * @param {{id: number, filename: string, sheet_name: string, columns: string[], row_count: number}} audience
     */
    function renderAudience(audience) {
        const hidden = /** @type {HTMLInputElement|null} */ (el('mm-audience-id'));
        if (hidden) hidden.value = String(audience.id);
        toggle('mm-merge-upload-state', true);
        toggle('mm-merge-info-state', false);
        setText('mm-merge-filename', audience.filename);
        setText(
            'mm-merge-meta',
            audience.row_count + ' ligne' + (audience.row_count > 1 ? 's' : '')
                + ' · feuille « ' + audience.sheet_name + ' »'
        );
        const columns = el('mm-merge-columns');
        if (columns) {
            columns.innerHTML = '<span class="form-text small mt-0 me-1">Colonnes :</span>'
                + audience.columns.map((c) => '<span class="badge bg-body-secondary text-body-emphasis border">' + escapeHtml(c) + '</span>').join(' ');
        }
    }

    /**
     * The variable menu is rebuilt from the freshly imported file, with
     * the first row's value as each column's sample hint — the same shape
     * the server rendered for an audience already attached.
     *
     * @param {number} audienceId
     */
    async function loadAudienceSample(audienceId) {
        const res = await api.getJson('/mass-mail/audiences/' + audienceId);
        if (!res.data?.success) return;
        renderVariableMenu(res.data.audience.columns, res.data.sample || {});
    }

    /**
     * @param {string[]} columns
     * @param {Record<string, string>} sample
     */
    function renderVariableMenu(columns, sample) {
        const dropdown = el('mm-variable-dropdown');
        const menu = el('mm-variable-menu');
        if (!dropdown || !menu) return;
        dropdown.classList.remove('d-none');
        menu.innerHTML = columns.map((column) => {
            const value = (sample[column] ?? '') !== '' ? sample[column] : '—';
            return '<li><button type="button" class="dropdown-item d-flex justify-content-between gap-3 mm-variable-item"'
                + ' data-column="' + escapeHtml(column) + '">'
                + '<span>' + escapeHtml(column) + '</span>'
                + '<span class="text-body-secondary small text-truncate" style="max-width: 10rem;">« '
                + escapeHtml(value) + ' »</span>'
                + '</button></li>';
        }).join('');
    }

    /** @param {string[]} warnings */
    function showMergeWarnings(warnings) {
        const box = el('mm-merge-warnings');
        if (!box) return;
        box.innerHTML = warnings.map((w) => '<div>' + escapeHtml(w) + '</div>').join('');
        box.classList.toggle('d-none', warnings.length === 0);
    }

    /**
     * A refused import reports every offending line at once — a titled
     * list, never one flattened sentence.
     *
     * @param {string[]} messages
     */
    function showMergeError(messages) {
        const box = el('mm-merge-error');
        if (!box) return;
        if (!messages.length) {
            box.classList.add('d-none');
            return;
        }
        box.innerHTML = '<div class="fw-semibold">Le fichier n\'a pas été accepté :</div>'
            + '<ul class="mb-0 mt-1">' + messages.map((m) => '<li>' + escapeHtml(m) + '</li>').join('') + '</ul>'
            + '<div class="small mt-1">Corrigez le fichier puis réimportez-le — aucune ligne n\'a été conservée.</div>';
        box.classList.remove('d-none');
    }

    /**
     * @param {string} id
     * @param {string} text
     */
    function setText(id, text) {
        const node = el(id);
        if (node) node.textContent = text;
    }

    // ---------------------------------------------------------------
    // 3. Variable insertion, where the caret is.
    // ---------------------------------------------------------------
    const subjectInput = /** @type {HTMLInputElement|null} */ (el('mm-subject'));
    const bodySurface = el('mm-body-content');
    if (subjectInput) subjectInput.addEventListener('focus', () => { insertTarget = 'subject'; });
    if (bodySurface) bodySurface.addEventListener('focus', () => { insertTarget = 'body'; });

    document.addEventListener('click', (event) => {
        const target = /** @type {HTMLElement|null} */ (event.target);
        const item = target === null ? null : target.closest('.mm-variable-item');
        if (item === null) return;
        insertVariable(/** @type {HTMLElement} */ (item).dataset.column || '');
    });

    /**
     * The braces are split ('{'+'{') so this file can never hand a Twig
     * template a literal token to evaluate, should it ever be inlined —
     * the same precaution the list page's script carries, and the intent
     * stays obvious.
     *
     * @param {string} column
     */
    function insertVariable(column) {
        const token = '{' + '{' + column + '}' + '}';
        if (insertTarget === 'subject' && subjectInput) {
            const start = subjectInput.selectionStart ?? subjectInput.value.length;
            const end = subjectInput.selectionEnd ?? subjectInput.value.length;
            subjectInput.value = subjectInput.value.slice(0, start) + token + subjectInput.value.slice(end);
            subjectInput.focus();
            subjectInput.setSelectionRange(start + token.length, start + token.length);
            return;
        }
        if (!bodySurface) return;
        bodySurface.focus();
        document.execCommand('insertText', false, token);
        // rich-text-form-field.js keeps the hidden input in step from the
        // surface's own `input` event; execCommand fires one, but a
        // browser that does not is one saved body lost.
        bodySurface.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // ---------------------------------------------------------------
    // 4a. The per-recipient preview (test mode, mail merge).
    // ---------------------------------------------------------------
    /**
     * The three controls that only mean anything once a row is on screen.
     *
     * Locked while the FIRST preview is in flight, and the reason is the
     * random opening row: `#mm-merge-offset` still reads 0 until that
     * fetch resolves, so a « Envoyer le test » clicked in that window
     * would send line 1 — the one line this screen deliberately stopped
     * opening on — while the page promises « les valeurs de la ligne
     * affichée dans l'aperçu ci-dessus » and no line is affichée yet.
     * Before the offset was random the two agreed by accident, which is
     * why this guard was not needed and now is.
     *
     * Locked from here and never in the template: that form's guarantee
     * is that it still works with this file absent (see the header), and
     * a `disabled` attribute in the markup would take that away for good
     * rather than for a few hundred milliseconds.
     *
     * @param {boolean} disabled
     */
    function setPreviewControlsDisabled(disabled) {
        ['mm-test-send-btn', 'mm-merge-prev-btn', 'mm-merge-next-btn'].forEach(function (id) {
            const node = /** @type {HTMLButtonElement|null} */ (el(id));
            if (node) node.disabled = disabled;
        });
    }

    /**
     * @param {number|null} offset the audience row to show, or null for
     *                             « somebody at random » — the server
     *                             picks, since only it knows how many
     *                             rows the file has.
     */
    async function loadMergePreview(offset) {
        const res = await api.getJson('/mass-mail/' + DATA.emailId + '/merge-preview'
            + (offset === null ? '' : '?offset=' + offset));
        const data = res.data;
        if (!data?.success) {
            // Nothing to show and nothing more to wait for. Give the
            // controls back rather than leaving the screen inert: the
            // preview box is visibly empty, so nobody is being told the
            // test carries a row they can see — and refusing the test
            // send for good over one failed fetch would be a worse
            // answer than the one that stood here before. The reason is
            // said: an empty preview alone does not explain a refusal.
            setPreviewControlsDisabled(false);
            showPreviewMessages([data?.error || "L'aperçu n'a pas pu être chargé."]);
            return;
        }

        const preview = data.preview;
        mergeOffset = preview.offset;
        const hidden = /** @type {HTMLInputElement|null} */ (el('mm-merge-offset'));
        if (hidden) hidden.value = String(mergeOffset);

        setText(
            'mm-merge-preview-position',
            'Ligne ' + preview.row_index + ' du fichier · ' + (preview.offset + 1) + ' / ' + preview.total
        );
        // Just the recipient: this now fills the « À : » of the message
        // header, where a sentence about which line of the file it came
        // from would be somebody else's business. That belongs to the
        // position indicator above, which is where it went.
        setText('mm-merge-preview-recipient', preview.recipient_label);
        // Every other address of the line, each a separate message — never
        // in the « À : », since no address is ever visible from another.
        setText('mm-merge-preview-recipient-note', preview.recipient_note || '');
        setText('mm-merge-preview-subject', preview.subject);
        const body = el('mm-merge-preview-body');
        // Server-rendered: the body was sanitized at save time and every
        // substituted value is HTML-escaped server-side.
        if (body) body.innerHTML = preview.body_html;

        const prev = /** @type {HTMLButtonElement|null} */ (el('mm-merge-prev-btn'));
        const next = /** @type {HTMLButtonElement|null} */ (el('mm-merge-next-btn'));
        if (prev) prev.disabled = preview.offset <= 0;
        if (next) next.disabled = preview.offset >= preview.total - 1;
        // A row is on screen and #mm-merge-offset now names it: the two
        // agree, so the test send may go.
        const testSend = /** @type {HTMLButtonElement|null} */ (el('mm-test-send-btn'));
        if (testSend) testSend.disabled = false;

        const warnings = [];
        if (preview.unknown_tokens.length) {
            warnings.push('Variable(s) inconnue(s) dans le message : '
                + preview.unknown_tokens.map((t) => '{' + '{' + t + '}' + '}').join(', ')
                + " — vérifiez l'orthographe des colonnes.");
        }
        if (preview.missing_values.length) {
            warnings.push("Cette ligne n'a pas de valeur pour : " + preview.missing_values.join(', ') + ' (remplacée par du vide).');
        }
        showPreviewMessages(warnings);
    }

    /** @param {string[]} messages */
    function showPreviewMessages(messages) {
        const box = el('mm-merge-preview-warnings');
        if (!box) return;
        box.innerHTML = messages.map((m) => '<div>' + escapeHtml(m) + '</div>').join('');
        box.classList.toggle('d-none', messages.length === 0);
    }

    const prevBtn = el('mm-merge-prev-btn');
    const nextBtn = el('mm-merge-next-btn');
    if (prevBtn) prevBtn.addEventListener('click', () => loadMergePreview(Math.max(0, mergeOffset - 1)));
    if (nextBtn) nextBtn.addEventListener('click', () => loadMergePreview(mergeOffset + 1));

    // ---------------------------------------------------------------
    // 4b. The send confirmation, with the number that makes it a real
    //     question.
    // ---------------------------------------------------------------
    /**
     * « Lancer l'envoi ? » on its own is a question about an unknown
     * quantity. The difference between 42 and 400 is the difference
     * between one section and the whole unit, and a wrong list looks
     * exactly like a right one until the mail is out.
     *
     * Asked fresh at the click, never read from what the page rendered:
     * the list behind the email is live. If the count cannot be had, the
     * send still asks — a list that cannot be counted can still be sent —
     * but says so, with the server's reason when it gave one (issue #579):
     * a dialog with no number and no word about it reads as the ordinary
     * question, and the manager confirms blind.
     *
     * @returns {Promise<string>}
     */
    async function recipientSentence() {
        const res = await api.getJson('/mass-mail/' + DATA.emailId + '/recipient-count');
        const data = res.data;
        if (!data?.success) return uncountedSentence(data?.error);
        const members = Number(data.members || 0);
        const rows = Number(data.rows || 0);
        if (data.count === 0 && members === 0 && rows === 0) return 'Cette liste ne désigne actuellement personne. ';

        // Messages — one per address — and, apart, the members it is meant
        // for (issue #999): a family address shared by three siblings is one
        // message and three members, and one figure for both was wrong one
        // way or the other on every family.
        let sentence = 'Cet email partira en ' + data.count + ' ' + (data.count > 1 ? 'messages' : 'message');
        if (rows > 0) {
            sentence += ' pour ' + rows + ' ' + (rows > 1 ? 'lignes du fichier' : 'ligne du fichier');
        }
        if (members > 0) {
            sentence += ' · ' + members + ' ' + (members > 1 ? 'animés ciblés' : 'animé ciblé');
        }

        return sentence + '. ';
    }

    /**
     * @param {unknown} error the server's reason, when the answer carried one
     * @returns {string}
     */
    function uncountedSentence(error) {
        const reason = typeof error === 'string' ? error.trim() : '';
        if (reason === '') return "Le nombre de destinataires n'a pas pu être calculé. ";

        return "Le nombre de destinataires n'a pas pu être calculé : " + reason
            + (/[.!?…]$/u.test(reason) ? ' ' : '. ');
    }

    const sendForm = /** @type {HTMLFormElement|null} */ (el('mm-start-sending-form'));
    if (sendForm) {
        sendForm.addEventListener('submit', async (event) => {
            if (sendForm.dataset.confirmed === '1') return;
            event.preventDefault();
            const count = await recipientSentence();
            const agreed = await window.ScoutMagicConfirm.ask({
                message: count + "Lancer l'envoi ? La liste des destinataires sera figée et l'envoi ne pourra plus être annulé.",
                confirmLabel: 'Envoyer',
                // Irreversible, but it destroys nothing — sending is the
                // whole point of the screen, so it gets the primary button.
                variant: 'primary',
            });
            if (!agreed) return;
            sendForm.dataset.confirmed = '1';
            sendForm.submit();
        });
    }

    updateListTypeUi();
    updateFutureYearWarning();
    if (DATA.status === 'test' && el('mm-merge-preview-zone')) {
        // No offset: the first line of the file is the one the author
        // already had in front of them while writing, so it is the one
        // line that proves nothing. The server picks a row at random —
        // see Service\MassMailService::getMergePreview().
        setPreviewControlsDisabled(true);
        void loadMergePreview(null);
    }
})();
