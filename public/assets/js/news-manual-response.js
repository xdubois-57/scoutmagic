/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Ajouter une réponse » on a form's responses page (issue #2201):
// modules/news/views/partials/_manual_response.html.twig, answered by
// Modules\News\Controller\ManualResponseController.
//
// The dialog's content comes from the server each time it opens, with its
// single-use token, and again when the respondent's account changes. What
// was typed survives everything but a success: a refusal, a double click
// and a lost connection all leave the dialog as it was, with its token.
//
// Everything that came off the wire is written with textContent; the one
// exception is the dialog's own HTML, rendered and escaped by Twig.
(function () {
    'use strict';

    var form = /** @type {HTMLFormElement|null} */ (document.querySelector('[data-manual-response]'));
    var modal = form ? /** @type {HTMLElement|null} */ (form.closest('.modal')) : null;
    if (!form || !modal) {
        return;
    }
    var dialog = modal;
    var formEl = form;
    var base = form.dataset.manualResponse || '';
    var save = /** @type {HTMLButtonElement} */ (dialog.querySelector('[data-manual-save]'));
    var errorBox = /** @type {HTMLElement} */ (dialog.querySelector('[data-manual-error]'));
    var LOST = 'Le site n\'a pas répondu. Réessayez : une réponse déjà enregistrée ne le sera pas deux fois.';

    /**
     * @typedef {{id: number, date: string, amount: string, account: string, state: string,
     *     attachable: boolean, available_cents: number}} Movement
     */

    // The communication as it was typed when `found` was read, null while
    // none has been. Compared rather than trusted: a letter typed since
    // makes the list on screen another communication's.
    /** @type {string|null} */
    var checked = null;
    /** @type {any} */
    var found = null;
    var checking = 0;
    var loading = 0;
    var saving = false;
    // The token of each account chosen since the dialog opened, '' for none.
    // Kept, so that choosing the same one again after a lost answer is still
    // a retry; one each, so that another family's response is not taken for
    // the first one's.
    /** @type {Map<string, string>} */
    var tokens = new Map();

    /** @param {string} selector */
    function el(selector) {
        return /** @type {HTMLElement|null} */ (formEl.querySelector(selector));
    }

    /** @param {string} selector */
    function input(selector) {
        return /** @type {HTMLInputElement|null} */ (formEl.querySelector(selector));
    }

    /** @param {number} cents */
    function euros(cents) {
        return (cents / 100).toFixed(2).replace('.', ',') + ' €';
    }

    function totalCents() {
        var cents = 0;
        formEl.querySelectorAll('.news-number-field[data-price]').forEach(function (field) {
            var number = /** @type {HTMLInputElement} */ (field);
            cents += (Number.parseFloat(number.value) || 0) * Math.round((Number.parseFloat(number.dataset.price || '') || 0) * 100);
        });
        return Math.round(cents);
    }

    /** Whether the family's own communication is the one asked for. */
    function wantsOwn() {
        var own = input('#manual-response-own');
        return own !== null && own.checked && totalCents() > 0;
    }

    /** @param {string} message empty to take it away */
    function showError(message) {
        errorBox.textContent = message;
        errorBox.hidden = message === '';
        if (message !== '') {
            errorBox.scrollIntoView?.({ block: 'nearest' });
        }
    }

    function clearFieldErrors() {
        formEl.querySelectorAll('[data-manual-field-error]').forEach(function (node) { node.remove(); });
        formEl.querySelectorAll('.is-invalid').forEach(function (node) { node.classList.remove('is-invalid'); });
    }

    /**
     * @param {number} fieldId
     * @param {string} message
     */
    function showFieldError(fieldId, message) {
        var field = el('[name="field_' + fieldId + '"], [name="field_' + fieldId + '[]"]');
        if (!field) {
            return;
        }
        field.classList.add('is-invalid');
        var note = document.createElement('div');
        note.className = 'invalid-feedback d-block';
        note.dataset.manualFieldError = '';
        note.textContent = message;
        field.closest('.mb-3')?.appendChild(note);
        field.focus();
    }

    function refreshSave() {
        var typed = input('#manual-response-communication');
        var ready = el('[data-manual-ready]') !== null;
        var free = found !== null && found.status === 'free' && typed !== null && checked === typed.value.trim();
        save.disabled = saving || !ready || (wantsOwn() && !free);
    }

    /** The movements ticked. @returns {Movement[]} */
    function ticked() {
        var ids = new Set(Array.from(formEl.querySelectorAll('[data-manual-movement]:checked')).map(function (box) {
            return Number(/** @type {HTMLInputElement} */ (box).value);
        }));
        return (found?.movements || []).filter(function (/** @type {Movement} */ row) { return ids.has(row.id); });
    }

    function refreshPayment() {
        var block = el('[data-manual-payment]');
        if (block) {
            var total = totalCents();
            block.hidden = total === 0;
            var totalEl = el('[data-manual-total]');
            if (totalEl) {
                totalEl.textContent = euros(total);
            }
            var own = el('[data-manual-own]');
            if (own) {
                own.hidden = !wantsOwn();
            }
            var summary = el('[data-manual-summary]');
            if (summary) {
                var sum = ticked().reduce(function (all, row) { return all + row.available_cents; }, 0);
                var left = total - sum;
                summary.textContent = euros(Math.min(sum, total)) + ' rattachés sur ' + euros(total) + ' dus'
                    + (left > 0 ? ' : il restera ' + euros(left) + ' à payer.' : '.')
                    + (left < 0 ? ' Les ' + euros(-left) + ' en trop seront un trop-perçu, à suivre dans les finances.' : '');
            }
        }
        refreshSave();
    }

    /**
     * @param {string} text
     * @param {string} className
     */
    function paragraph(text, className) {
        var p = document.createElement('p');
        p.className = className;
        p.textContent = text;
        return p;
    }

    /**
     * One movement as a labelled checkbox: a stacked list rather than a
     * table, so that a phone reads it whole. One that cannot pay for this
     * response is shown with the reason, and no way to tick it.
     *
     * @param {Movement} row
     */
    function movementRow(row) {
        var item = document.createElement('li');
        item.className = 'list-group-item';
        var line = document.createElement('div');
        line.className = 'form-check mb-0';
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.className = 'form-check-input';
        box.id = 'manual-response-movement-' + row.id;
        box.value = String(row.id);
        box.dataset.manualMovement = '';
        box.checked = row.attachable;
        box.disabled = !row.attachable;
        var label = document.createElement('label');
        label.className = 'form-check-label d-block';
        label.htmlFor = box.id;
        var head = document.createElement('span');
        head.className = 'd-flex justify-content-between gap-2';
        [row.date, row.amount].forEach(function (text, index) {
            var part = document.createElement(index === 0 ? 'span' : 'strong');
            part.textContent = text;
            head.appendChild(part);
        });
        var detail = document.createElement('span');
        detail.className = 'd-block small text-body-secondary';
        detail.textContent = row.account + ' · ' + row.state;
        label.append(head, detail);
        line.append(box, label);
        item.appendChild(line);
        return item;
    }

    function drawState() {
        var state = el('[data-manual-state]');
        if (!state) {
            return;
        }
        state.replaceChildren();
        if (found) {
            var free = found.status === 'free';
            state.appendChild(paragraph(found.message, 'small mb-2 ' + (free ? 'text-success' : 'text-danger')));
            if (free && !found.history_complete) {
                state.appendChild(paragraph(
                    'La liste est peut-être incomplète : certains anciens mouvements n\'ont pas encore pu être '
                        + 'relus. S\'il manque un versement, vérifiez-le dans les mouvements du compte.',
                    'small mb-2 text-warning-emphasis'
                ));
            }
            if (free && found.movements.length > 0) {
                var list = document.createElement('ul');
                list.className = 'list-group mb-2';
                found.movements.forEach(function (/** @type {Movement} */ row) { list.appendChild(movementRow(row)); });
                var summary = paragraph('', 'small mb-1 fw-semibold');
                summary.dataset.manualSummary = '';
                state.append(list, summary, paragraph(
                    'Un mouvement décoché ne sera jamais rattaché automatiquement à cette réponse.',
                    'small text-body-secondary mb-0'
                ));
            }
        }
        refreshPayment();
    }

    /** Asks what the communication typed is worth. */
    async function check() {
        var typed = input('#manual-response-communication');
        var value = typed ? typed.value.trim() : '';
        if (value === '' || value === checked) {
            return;
        }
        var mine = ++checking;
        var res = await window.ScoutMagicApi.postJson(base + '/communication', { communication: value });
        if (mine !== checking) {
            return;
        }
        if (!res.ok || !res.data?.success) {
            showError(res.data?.error || LOST);
            return;
        }
        checked = value;
        found = res.data;
        drawState();
    }

    function forgetCheck() {
        checking++;
        checked = null;
        found = null;
        drawState();
    }

    /**
     * The dialog's content, for this account or for none.
     *
     * @param {string} accountId
     */
    async function load(accountId) {
        var mine = ++loading;
        var text = '';
        try {
            var res = await fetch(base + '/fields' + (accountId ? '?account_id=' + encodeURIComponent(accountId) : ''));
            text = res.ok ? await res.text() : '';
        } catch {
            text = '';
        }
        if (mine !== loading) {
            return;
        }
        if (text === '') {
            showError('La fenêtre n\'a pas pu être préparée. Fermez-la, puis réessayez.');
            return;
        }
        checked = null;
        found = null;
        checking++;
        showError('');
        // Rendered by Twig, every value escaped: see the header.
        formEl.innerHTML = text;
        var token = input('[name="token"]');
        if (token) {
            token.value = tokens.get(accountId) || token.value;
            tokens.set(accountId, token.value);
        }
        window.ScoutMagicSearchPicker?.wireAll(formEl);
        refreshPayment();
    }

    /** Everything the form holds, a name ending in [] as a list. */
    function values() {
        /** @type {Record<string, any>} */
        var body = {};
        new FormData(formEl).forEach(function (value, name) {
            if (typeof value !== 'string') {
                return; // A file: the form has no field for one.
            }
            if (name.endsWith('[]')) {
                var key = name.slice(0, -2);
                body[key] = (body[key] || []).concat(value);
            } else {
                body[name] = value;
            }
        });
        if (!wantsOwn()) {
            body.communication_mode = 'generate';
        }
        body.attach = ticked().map(function (row) { return row.id; });
        body.fingerprint = found?.fingerprint || '';
        return body;
    }

    async function submit() {
        if (saving) {
            return;
        }
        saving = true;
        refreshSave();
        showError('');
        clearFieldErrors();
        var res = await window.ScoutMagicApi.postJson(base, values());
        var data = res.data || {};
        if (res.ok && data.success) {
            // The page says it, with the response in its list. Still
            // « saving »: nothing more may leave from here.
            window.location.reload();
            return;
        }
        saving = false;
        showError(data.error || LOST);
        if (data.field_id) {
            showFieldError(data.field_id, data.error);
        }
        if (data.recheck) {
            // The list on screen is no longer the one to choose from.
            forgetCheck();
            await check();
        }
        refreshSave();
    }

    dialog.addEventListener('show.bs.modal', function () {
        // Emptied first: yesterday's answers must not be sent under a
        // token of today while the new content is on its way.
        formEl.replaceChildren();
        tokens.clear();
        showError('');
        refreshSave();
        void load('');
    });
    formEl.addEventListener('search-picker:change', function (event) {
        var picked = /** @type {CustomEvent} */ (event).detail.selected[0];
        if (picked) {
            void load(String(picked.id));
        } else {
            // The account's own fields go with it, those on their way too.
            loading++;
            el('[data-manual-ready]')?.remove();
            refreshPayment();
        }
    });
    formEl.addEventListener('input', function (event) {
        if (/** @type {HTMLElement} */ (event.target).id === 'manual-response-communication') {
            forgetCheck();
        } else {
            refreshPayment();
        }
    });
    formEl.addEventListener('change', function (event) {
        if (/** @type {HTMLElement} */ (event.target).id === 'manual-response-communication') {
            void check();
        } else {
            refreshPayment();
        }
    });
    formEl.addEventListener('click', function (event) {
        if (/** @type {HTMLElement} */ (event.target).closest('[data-manual-check]')) {
            void check();
        }
    });
    formEl.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && /** @type {HTMLElement} */ (event.target).id === 'manual-response-communication') {
            event.preventDefault();
            void check();
        }
    });
    formEl.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!save.disabled) {
            void submit();
        }
    });
})();
