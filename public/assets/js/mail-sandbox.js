/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Mail sandbox (modules/test_tools/views/mail_sandbox.html.twig): the
// « type this word to confirm » gate on « Tout supprimer ». Extracted
// from the template's inline <script> so the Vitest suite can exercise
// the production code directly (tests/js/mail-sandbox.test.js).
//
// Convenience only — the server compares the word again and refuses the
// request outright when it does not match. The word rides in
// `data-confirmation-word` on the field rather than being interpolated
// into a script body.
(function () {
    var keyword = /** @type {HTMLInputElement|null} */ (
        document.getElementById('sandbox-empty-keyword')
    );
    var submit = /** @type {HTMLButtonElement|null} */ (
        document.getElementById('sandbox-empty-submit')
    );

    // A no-op on every other page of the site.
    if (!keyword || !submit) {
        return;
    }

    var expected = keyword.dataset.confirmationWord || '';

    keyword.addEventListener('input', function () {
        submit.disabled = keyword.value !== expected;
    });
})();

// « Destinataires autorisés » dialog (issue #1702). Adding and removing
// only edit the list in the page; nothing is saved before « Enregistrer »,
// which posts every `recipients[]` field at once. The server validates the
// whole list again and refuses it outright, so the checks here only spare
// a round trip — they are never the control.
//
// Opening the dialog is Bootstrap's, like every dialog of the site.
// Without this script it still saves: the address field is itself a
// `recipients[]` field, so typing one address and saving adds it, and
// every listed address rides in its own hidden field — removing one is
// what needs this script.
(function () {
    var form = /** @type {HTMLFormElement|null} */ (
        document.getElementById('sandbox-recipients-form')
    );
    if (!form) {
        return;
    }

    var input = /** @type {HTMLInputElement} */ (document.getElementById('sandbox-recipient-input'));
    var addButton = document.getElementById('sandbox-recipient-add');
    var list = document.getElementById('sandbox-recipient-list');
    var empty = document.getElementById('sandbox-recipient-empty');
    var feedback = document.getElementById('sandbox-recipient-feedback');
    var dialog = form.closest('.modal');

    // Same reading as the server's normalisation: trimmed, lower-cased.
    /** @param {string} value */
    function normalize(value) {
        return value.trim().toLowerCase();
    }

    /** @param {string} message */
    function showError(message) {
        feedback.textContent = message;
        input.setAttribute('aria-invalid', 'true');
    }

    function clearError() {
        feedback.textContent = '';
        input.removeAttribute('aria-invalid');
    }

    /** @returns {string[]} */
    function listed() {
        return Array.prototype.map.call(
            list.querySelectorAll('input[type="hidden"][name="recipients[]"]'),
            /** @param {HTMLInputElement} field */
            function (field) { return normalize(field.value); }
        );
    }

    // An unreadable saved list still lets its addresses through, so the
    // « aucun e-mail ne part » of the empty state would be false there.
    var listUnreadable = form.dataset.listUnreadable !== undefined;

    function refreshEmptyState() {
        empty.classList.toggle('d-none', listUnreadable || list.children.length > 0);
    }

    /** @param {string} address */
    function appendItem(address) {
        var item = document.createElement('li');
        item.className = 'list-group-item d-flex align-items-center justify-content-between gap-2';

        var label = document.createElement('span');
        label.className = 'text-break';
        label.textContent = address;

        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'recipients[]';
        hidden.value = address;

        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-sm btn-outline-danger';
        remove.dataset.removeRecipient = '';
        remove.setAttribute('aria-label', 'Retirer ' + address);
        remove.textContent = 'Retirer';

        item.append(label, hidden, remove);
        list.appendChild(item);
    }

    /** @param {string[]} addresses */
    function replaceList(addresses) {
        list.textContent = '';
        addresses.forEach(appendItem);
        refreshEmptyState();
    }

    function add() {
        var address = normalize(input.value);
        if (address === '') {
            showError('Saisissez une adresse e-mail.');
            input.focus();
            return;
        }
        // The browser's own reading of type="email", plus the wildcards
        // the server refuses: a whole domain is never a valid entry.
        if (!input.checkValidity() || /[*?%]/.test(address)) {
            showError('« ' + address + ' » n\'est pas une adresse e-mail valide.');
            input.focus();
            return;
        }
        if (listed().includes(address)) {
            showError('« ' + address + ' » figure déjà dans la liste.');
            input.focus();
            return;
        }
        var max = Number(form.dataset.maxRecipients || '0');
        if (max > 0 && list.children.length >= max) {
            showError('La liste ne peut pas dépasser ' + max + ' adresses.');
            input.focus();
            return;
        }

        appendItem(address);
        refreshEmptyState();
        clearError();
        input.value = '';
        input.focus();
    }

    addButton.addEventListener('click', add);

    // Enter in the field adds the address instead of saving the list.
    input.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            add();
        }
    });

    input.addEventListener('input', clearError);

    list.addEventListener('click', function (event) {
        var target = /** @type {HTMLElement} */ (event.target);
        var button = target.closest('[data-remove-recipient]');
        if (!button) {
            return;
        }
        var item = button.closest('li');
        // Focus goes to the next address's button, else back to the field,
        // never lost on the removed node.
        var next = item.nextElementSibling || item.previousElementSibling;
        item.remove();
        refreshEmptyState();
        var nextButton = next ? /** @type {HTMLElement|null} */ (next.querySelector('[data-remove-recipient]')) : null;
        (nextButton || input).focus();
    });

    // Closing without saving throws the edits away: reopening shows the
    // saved list again, never a half-edited one that looks saved.
    if (dialog) {
        dialog.addEventListener('hidden.bs.modal', function () {
            var saved = [];
            try {
                saved = JSON.parse(form.dataset.savedRecipients || '[]');
            } catch (e) {
                saved = [];
            }
            replaceList(Array.isArray(saved) ? saved : []);
            input.value = '';
            clearError();
        });

        dialog.addEventListener('shown.bs.modal', function () {
            input.focus();
        });

        // A refused save comes back with the dialog to reopen on what was
        // submitted, the server's reasons already in the feedback zone.
        if (form.dataset.openOnLoad !== undefined && typeof bootstrap !== 'undefined') {
            bootstrap.Modal.getOrCreateInstance(dialog).show();
        }
    }
})();
