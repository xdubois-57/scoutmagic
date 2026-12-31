/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The « Connexion renforcée » switch of « Mon compte › Sécurité » (issue
// #2261, decision D6). The card renders a form with the switch and a plain
// button, so that without this script the button does the job; this hides
// the button and makes the switch submit the form instead.
//
// The switch never shows a state the server has not confirmed: it is put
// back as it was, and the form submitted — turning it on reloads the page
// (or opens « Protégez votre compte »), turning it off goes through the
// confirmation dialog (confirm.js, the form's `data-confirm`), and a
// cancelled dialog leaves it on, as it really still is.
(function () {
    document.querySelectorAll('form[data-strong-auth-switch]').forEach(function (node) {
        const form = /** @type {HTMLFormElement} */ (node);
        const toggle = /** @type {HTMLInputElement|null} */ (form.querySelector('input[role="switch"]'));
        const fallback = /** @type {HTMLElement|null} */ (form.querySelector('[data-strong-auth-fallback]'));
        if (!toggle || toggle.disabled) {
            return;
        }
        if (fallback) {
            fallback.hidden = true;
        }
        toggle.addEventListener('change', function () {
            toggle.checked = !toggle.checked;
            form.requestSubmit();
        });
    });
})();
