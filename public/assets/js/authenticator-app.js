/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Application d'authentification » (issue #2261): the three steps of
// /account/authenticator-app, one at a time — and every step of « Protégez
// votre compte » (/account/strong-auth), which adds its own before them and
// strong-auth.js for what only it has.
//
// The page renders every step, so without this script it reads top to
// bottom and still works. This shows the step named by the card's
// `data-start-step` (the code step again after a wrong code; the first
// step when it names none of the page's), moves between
// steps on `data-setup-next` once the step's fields are valid, and keeps
// only one of the two ways to add the
// account: the QR code on a computer, the otpauth:// button on a phone (a
// coarse pointer is the test — a phone cannot scan its own screen).
//
// « Copier » copies the key the page shows, the text of the element its
// `data-setup-copy` names. Without the Clipboard API it stays hidden: the
// key can still be selected by hand.
(function () {
    const card = document.getElementById('authenticator-app-setup');
    if (!card) {
        return;
    }

    const steps = /** @type {NodeListOf<HTMLElement>} */ (card.querySelectorAll('[data-setup-step]'));

    /** @param {string} name */
    function show(name) {
        steps.forEach(function (step) {
            step.hidden = step.dataset.setupStep !== name;
        });
        if (name === 'code') {
            const input = /** @type {HTMLInputElement|null} */ (document.getElementById('authenticator-app-code'));
            input?.focus();
        }
    }

    const names = Array.from(steps, function (step) { return step.dataset.setupStep ?? ''; });
    const start = card.dataset.startStep ?? '';
    show(names.includes(start) ? start : (names[0] ?? 'install'));

    // A step's fields are checked before leaving it forward: the form is sent from
    // the last step, and a required field left empty on a hidden step
    // would block it without a word. The two passwords must also match.
    /** @param {HTMLElement} step */
    function stepIsValid(step) {
        const fields = /** @type {NodeListOf<HTMLInputElement>} */ (step.querySelectorAll('input'));
        const passwords = Array.from(fields).filter(function (field) { return field.type === 'password'; });
        if (passwords.length === 2) {
            passwords[1].setCustomValidity(
                passwords[0].value === passwords[1].value ? '' : 'Les deux mots de passe diffèrent.'
            );
        }
        for (const field of fields) {
            if (!field.checkValidity()) {
                field.reportValidity();
                return false;
            }
        }
        return true;
    }

    card.querySelectorAll('[data-setup-next]').forEach(function (button) {
        button.addEventListener('click', function () {
            const target = /** @type {HTMLElement} */ (button).dataset.setupNext ?? 'install';
            const step = /** @type {HTMLElement|null} */ (button.closest('[data-setup-step]'));
            // Only on the way forward: going back never asks for anything.
            const forward = step !== null && names.indexOf(target) > names.indexOf(step.dataset.setupStep ?? '');
            if (forward && step !== null && !stepIsValid(step)) {
                return;
            }
            show(target);
        });
    });

    const onPhone = typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches;
    card.querySelectorAll('[data-setup-device]').forEach(function (block) {
        const element = /** @type {HTMLElement} */ (block);
        element.hidden = (element.dataset.setupDevice === 'phone') !== onPhone;
    });

    const clipboard = navigator.clipboard;
    if (!clipboard || typeof clipboard.writeText !== 'function') {
        return;
    }
    card.querySelectorAll('button[data-setup-copy]').forEach(function (node) {
        const button = /** @type {HTMLButtonElement} */ (node);
        const label = button.textContent ?? '';
        button.hidden = false;
        button.addEventListener('click', function () {
            const source = document.getElementById(button.dataset.setupCopy ?? '');
            // Copied without its spaces: every app accepts the key either
            // way, and some refuse a pasted space.
            const value = (source?.textContent ?? '').replace(/\s+/g, '');
            if (value === '') {
                return;
            }
            clipboard.writeText(value).then(
                function () { button.textContent = 'Copié'; },
                function () { button.textContent = 'Copie impossible : sélectionnez la clé'; }
            );
            window.setTimeout(function () { button.textContent = label; }, 3000);
        });
    });
})();
