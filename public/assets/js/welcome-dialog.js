/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Bienvenue dans votre application ! » — the welcome dialog the
// installed application offers (partials/welcome_dialog.html.twig,
// ARCHITECTURE.md §8.111, #1810): a digital key and push notifications,
// two independent proposals in one dialog.
//
// The server has already decided which proposals this ACCOUNT may be
// offered (signed in, profile complete, cookies answered, never refused,
// no key yet and a recent sign-in for the key, a VAPID pair for push).
// What is left is the half only a browser knows, and it is the whole
// point of the feature: is this page being read inside the installed
// application, and can this device carry out each proposal? A proposal it
// cannot carry out is removed from the dialog, never greyed out; with
// none left, the dialog does not open.
//
// **That decision is synchronous, and it has to be.** This file runs
// immediately before /assets/js/help-discovery.js, which opens the tips
// dialog on load — so the flag below has to be set before that script's
// first statement, or two modals stack. Which is why the push test is
// `Notification.permission === 'default'` rather than "does this device
// have a subscription" (the second is a promise, and the first implies
// it), and the key test is `PublicKeyCredential` being there rather than
// `isUserVerifyingPlatformAuthenticatorAvailable()`, a promise too. The
// registration asks for a built-in authenticator (WebAuthnService sets
// `authenticatorAttachment: 'platform'`), so that promise is still asked
// once the dialog is open: a device that has none loses the proposal
// before the reader can try it, and it is never sent as declined.
//
// One network call, at the close: the proposals the reader declined.
// Configured is not declined; a technical failure (network, server, a
// sign-in grown too old for a key) is not a choice either; and a
// permission the device itself refused is remembered by the device. Only
// what is left — presented, not configured, not failed — is sent, and the
// server remembers it for the account.
(function () {
    var ENDPOINT = '/api/welcome/answer';

    // Same two-sided test as offline-cache.js and file-viewer.js: the
    // media query everywhere, and iOS Safari's own flag, which is the only
    // signal there.
    /** @returns {boolean} */
    function isInstalledApplication() {
        return window.matchMedia?.('(display-mode: standalone)').matches
            || window.navigator.standalone === true;
    }

    /**
     * @param {HTMLElement} section
     * @returns {boolean} whether this device can still be asked for push
     */
    function pushPossible(section) {
        var subscriber = window.ScoutMagicPush;
        return !!subscriber && subscriber.isSupported(section.dataset.vapidPublicKey || '')
            && typeof Notification !== 'undefined' && Notification.permission === 'default';
    }

    /** @returns {boolean} whether this browser can create a key at all */
    function passkeyPossible() {
        return !!window.ScoutMagicPasskeys?.isSupported();
    }

    /**
     * A proposal this device cannot carry out leaves the page entirely, so
     * nothing reads it, focuses it or sends it as declined.
     *
     * @param {Element|null} section
     * @param {(section: HTMLElement) => boolean} possible
     * @returns {HTMLElement|null} the section, when it stays
     */
    function keptIf(section, possible) {
        if (!(section instanceof HTMLElement)) {
            return null;
        }
        if (possible(section)) {
            return section;
        }
        section.remove();
        return null;
    }

    // Set before anything else can return: help-discovery.js reads this
    // to know whether the page already has a dialog in it.
    // `opened` settles once the dialog has decided for good: true when it
    // opened, false when it did not — help-discovery.js then shows its tips
    // after all, rather than standing down for a dialog that never came.
    window.ScoutMagicWelcome = { showing: false, opened: Promise.resolve(false) };

    var modal = document.getElementById('welcome-modal');
    if (!modal) {
        return;
    }

    if (!isInstalledApplication()) {
        return;
    }

    var push = window.ScoutMagicPush;
    var passkeys = window.ScoutMagicPasskeys;
    var pushSection = keptIf(modal.querySelector('[data-welcome-proposal="push"]'), pushPossible);
    var passkeySection = keptIf(modal.querySelector('[data-welcome-proposal="passkey"]'), passkeyPossible);
    var vapidPublicKey = pushSection?.dataset.vapidPublicKey || '';
    if (!pushSection && !passkeySection) {
        return;
    }

    window.ScoutMagicWelcome.showing = true;

    /**
     * Where each proposal stands. 'offered' is the only state a close
     * turns into a refusal.
     *
     * - offered:  shown, not configured — includes a key prompt the reader
     *             closed (« annulé »), since that is the reader's choice
     * - pending:  a ceremony or a permission request is under way; closing
     *             now is not a refusal, whatever it later turns into
     * - absent:   the device turned out not to carry it out
     * - done:     configured on this device
     * - device:   the device refused the permission; it remembers that
     * - failed:   a technical failure — nothing to record, retry possible
     * - stale:    the sign-in is too old to add a key; next sign-in
     *
     * @type {{push?: string, passkey?: string}}
     */
    var state = {};
    if (pushSection) state.push = 'offered';
    if (passkeySection) state.passkey = 'offered';

    var laterButton = /** @type {HTMLElement|null} */ (modal.querySelector('[data-welcome-later]'));
    var doneButton = /** @type {HTMLElement|null} */ (modal.querySelector('[data-welcome-done]'));
    var scopeNote = /** @type {HTMLElement|null} */ (modal.querySelector('[data-welcome-scope]'));

    /**
     * Shows one of a section's notices, hiding its others.
     *
     * @param {HTMLElement|null} section
     * @param {string|null} which the data-attribute of the notice to show
     * @param {string} [text] replaces the notice's text when given
     */
    function notice(section, which, text) {
        if (!section) return;
        section.querySelectorAll('output, [role="alert"]').forEach(function (el) {
            el.classList.add('d-none');
        });
        if (!which) return;
        var el = section.querySelector('[' + which + ']');
        if (el) {
            if (text) el.textContent = text;
            el.classList.remove('d-none');
        }
    }

    /** @param {Element|null} el */
    function hide(el) {
        if (el) el.classList.add('d-none');
    }

    // « Plus tard » and its scope while something can still be declined
    // or is still under way; « Terminé » alone once nothing is left to
    // configure. Both directions: a proposal can come back to `offered` (a
    // cancelled prompt) after the other one settled, and its refusal must
    // never go out without the scope sentence on screen.
    function refreshFooter() {
        var open = Object.values(state).some(function (s) {
            return s === 'offered' || s === 'failed' || s === 'pending';
        });
        [laterButton, scopeNote].forEach(function (el) {
            if (el) el.classList.toggle('d-none', !open);
        });
        if (doneButton) doneButton.classList.toggle('d-none', open);
    }

    var api = window.ScoutMagicApi;

    /**
     * @param {HTMLButtonElement} button
     * @param {() => Promise<void>} work
     */
    function run(button, work) {
        if (api) {
            void api.withDisabled(button, work);
        } else {
            void work();
        }
    }

    // --- Connexion simplifiée -------------------------------------------

    if (passkeySection && passkeys) {
        var section = passkeySection;
        var registrar = passkeys;
        var passkeyButton = /** @type {HTMLButtonElement|null} */ (section.querySelector('[data-welcome-passkey-action]'));
        var passkeyForm = section.querySelector('[data-welcome-passkey-form]');
        var labelInput = /** @type {HTMLInputElement|null} */ (section.querySelector('#welcome-passkey-label'));

        /** @returns {Promise<void>} */
        var addKey = async function () {
            // A missing name is not an attempt: the proposal stays as it was.
            var name = registrar.readName(labelInput, section.querySelector('#welcome-passkey-label-error'));
            if (!name) {
                return;
            }
            state.passkey = 'pending';
            var result = await registrar.register(name);
            switch (result.status) {
                case 'registered':
                    state.passkey = 'done';
                    hide(passkeyForm);
                    notice(section, 'data-welcome-passkey-success');
                    break;
                case 'cancelled':
                    // Closing the device's prompt is the reader's choice:
                    // the proposal stays open, and stays a refusal if the
                    // dialog is closed now.
                    state.passkey = 'offered';
                    notice(section, 'data-welcome-passkey-cancelled');
                    break;
                case 'reauth':
                    // No re-authentication from here (the maintainer's
                    // decision on #1810): the next sign-in offers the key
                    // again, and nothing is recorded.
                    state.passkey = 'stale';
                    hide(passkeyForm);
                    notice(section, 'data-welcome-passkey-stale');
                    break;
                default:
                    state.passkey = 'failed';
                    notice(section, 'data-welcome-passkey-error', result.message || 'L\'enregistrement a échoué.');
            }
            refreshFooter();
        };

        if (passkeyButton) {
            var keyButton = passkeyButton;
            keyButton.addEventListener('click', function () {
                run(keyButton, addKey);
            });
        }

    }

    // --- Notifications push ---------------------------------------------

    if (pushSection && push) {
        var pushBox = pushSection;
        var subscriber = push;
        var pushButton = /** @type {HTMLButtonElement|null} */ (pushBox.querySelector('[data-welcome-push-action]'));

        /** @returns {Promise<void>} */
        var enablePush = async function () {
            state.push = 'pending';
            var status = await subscriber.enable(vapidPublicKey);
            if (status === 'enabled') {
                state.push = 'done';
                hide(pushButton);
                notice(pushBox, 'data-welcome-push-success');
            } else if (status === 'denied') {
                // Final for this device — the browser will not ask again
                // and remembers it on its own. Not an account refusal: a
                // second device may still be asked.
                state.push = 'device';
                hide(pushButton);
                notice(pushBox, 'data-welcome-push-denied');
            } else {
                state.push = 'failed';
                notice(pushBox, 'data-welcome-push-error');
            }
            refreshFooter();
        };

        if (pushButton) {
            var bellButton = pushButton;
            bellButton.addEventListener('click', function () {
                run(bellButton, enablePush);
            });
        }
    }

    // --- The close ------------------------------------------------------

    /**
     * Sends the answer, and once more if it did not arrive: a « Plus
     * tard » lost on the way would only bring the proposal back, which is
     * safe, but the reader was told it was recorded. The same payload both
     * times, so a duplicate is harmless (the server's writes are
     * idempotent).
     *
     * @param {{declined: string[]}} payload
     * @param {number} attemptsLeft
     * @returns {Promise<void>}
     */
    async function sendAnswer(payload, attemptsLeft) {
        if (!api) return;
        var res = await api.postJson(ENDPOINT, payload);
        if (!res.ok && attemptsLeft > 1) {
            await sendAnswer(payload, attemptsLeft - 1);
        }
    }

    // One answer and one only: « Plus tard », « Terminé », the close
    // cross, Escape and a click on the backdrop all arrive here.
    var settled = false;
    modal.addEventListener('hidden.bs.modal', function () {
        if (settled) return;
        settled = true;

        var declined = Object.keys(state).filter(function (key) {
            return state[/** @type {'push'|'passkey'} */ (key)] === 'offered';
        });
        void sendAnswer({ declined: declined }, 2);
    });

    /** @returns {boolean} whether the dialog opened */
    function open() {
        if (!Object.values(state).some(function (s) { return s !== 'absent'; })) {
            window.ScoutMagicWelcome.showing = false;
            return false;
        }
        refreshFooter();
        if (window.bootstrap) {
            window.bootstrap.Modal.getOrCreateInstance(modal).show();
        }
        return true;
    }

    // The asynchronous half of the key test (see the header), asked BEFORE
    // the dialog opens: no built-in authenticator, no key proposal. A few
    // milliseconds, during which `showing` already holds the tips back.
    // Asking after opening would mean closing a dialog still fading in,
    // which Bootstrap silently ignores — an empty dialog left on screen.
    /**
     * @param {HTMLElement|null} box the key proposal, when still there
     * @returns {Promise<boolean>} whether the dialog opened
     */
    function openOnceTheDeviceAnswered(box) {
        if (!box || !passkeys) {
            return Promise.resolve(open());
        }
        return passkeys.hasPlatformAuthenticator().then(function (available) {
            if (!available) {
                state.passkey = 'absent';
                box.remove();
            }
            return open();
        });
    }

    window.ScoutMagicWelcome.opened = openOnceTheDeviceAnswered(passkeySection);
}());
