/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Protégez votre compte » (/account/strong-auth, issue #2261, decision
// D13): what the assistant has beyond the app's three steps, which
// authenticator-app.js already shows one at a time.
//
// - **The optional key.** Its step and its line in the list are hidden by
//   the page; they appear only where this device can create a key
//   (ScoutMagicPasskeys, passkey-register.js), and « Commencer » then leads
//   there. Created, the key is saved at once by the usual endpoints — with
//   its security e-mail — and the assistant moves on; skipped, nothing
//   happens. It is kept whatever follows.
// - **« Étape n sur N »** on each step, counted over the steps this page
//   really shows: three to five, depending on what is missing.
(function () {
    const form = document.querySelector('[data-strong-auth]');
    if (!form) {
        return;
    }

    const keyStep = /** @type {HTMLElement|null} */ (form.querySelector('[data-key-step]'));
    const keyLine = /** @type {HTMLElement|null} */ (form.querySelector('[data-intro-step="key"]'));
    const start = /** @type {HTMLButtonElement|null} */ (form.querySelector('[data-intro-start]'));
    const skip = /** @type {HTMLButtonElement|null} */ (form.querySelector('[data-key-skip]'));

    /** Numbers the steps shown, the introduction aside. */
    function count() {
        const shown = Array.from(form.querySelectorAll('[data-setup-step]')).filter(function (step) {
            const element = /** @type {HTMLElement} */ (step);
            return element.dataset.setupStep !== 'intro' && (element !== keyStep || keyStep.dataset.offered === '1');
        });
        shown.forEach(function (step, index) {
            const line = step.querySelector('[data-step-count]');
            if (line) {
                line.textContent = 'Étape ' + (index + 1) + ' sur ' + shown.length;
            }
        });
    }

    count();

    const passkeys = window.ScoutMagicPasskeys;
    if (!keyStep || !passkeys || !passkeys.isSupported()) {
        return;
    }

    void passkeys.hasPlatformAuthenticator().then(function (available) {
        if (!available) {
            return;
        }
        keyStep.dataset.offered = '1';
        if (keyLine) {
            keyLine.hidden = false;
        }
        if (start) {
            start.dataset.setupNext = 'key';
        }
        count();
    });

    const create = /** @type {HTMLButtonElement|null} */ (keyStep.querySelector('[data-key-create]'));
    const input = /** @type {HTMLInputElement|null} */ (keyStep.querySelector('#strong-auth-passkey-label'));
    const error = /** @type {HTMLElement|null} */ (keyStep.querySelector('#strong-auth-passkey-error'));
    if (!create) {
        return;
    }

    /** @param {string} message */
    function say(message) {
        if (error) {
            error.textContent = message;
            error.hidden = message === '';
        }
    }

    create.addEventListener('click', function () {
        const name = passkeys.readName(input, null);
        if (!name) {
            say('Donnez un nom à cette clé.');
            return;
        }
        say('');
        create.disabled = true;
        void passkeys.register(name).then(function (result) {
            create.disabled = false;
            if (result.status === 'registered') {
                skip?.click();
                return;
            }
            if (result.status === 'reauth' && result.reauthUrl) {
                window.location.assign(result.reauthUrl);
                return;
            }
            say(result.message ?? 'L\'enregistrement a échoué.');
        });
    });
})();
