/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Bien démarrer dans votre unité » — the device half of the home page's
// getting-started card (partials/getting_started_card.html.twig,
// ARCHITECTURE.md §8.131, #1812).
//
// The server has already kept only the lines this ACCOUNT still needs.
// Three of them also depend on the device, and ship hidden: this file shows
// each one once the device has said it can carry it out, and removes it
// otherwise — absent, never greyed out. The card is shown while one line is
// left, and hidden when none is.
//
// - Installing the application: never inside it. Offered with the
//   browser's own prompt when the browser announced one
//   (`beforeinstallprompt`, Chromium), or with the help page on iOS
//   Safari, whose installation is manual and announced by nothing — the
//   one browser that says it is NOT standalone (`navigator.standalone ===
//   false`). Anywhere else the site cannot tell whether installing is
//   possible, so the line stays hidden rather than promising it.
// - A digital key: the same two tests as the welcome dialog
//   (welcome-dialog.js) — a browser that can create one, then a built-in
//   authenticator, which is what the registration asks for.
// - Notifications: Web Push available, and a permission this device has
//   neither granted nor refused. A device that refused is not asked again
//   by a shortcut: the browser remembers that answer, and « Mon compte »
//   explains how to change it.
//
// Nothing here opens a dialog, asks for a permission or writes to the
// server: every action is a link or a button the reader presses.
(function () {
    var found = document.querySelector('[data-getting-started]');
    if (!(found instanceof HTMLElement)) {
        return;
    }
    /** @type {HTMLElement} */
    var card = found;

    // Same two-sided test as welcome-dialog.js and offline-cache.js.
    /** @returns {boolean} */
    function isInstalledApplication() {
        return window.matchMedia?.('(display-mode: standalone)').matches
            || window.navigator.standalone === true;
    }

    /** @param {string} name @returns {HTMLElement|null} */
    function step(name) {
        var element = card.querySelector('[data-getting-started-step="' + name + '"]');
        return element instanceof HTMLElement ? element : null;
    }

    /** The card shows exactly while one of its lines does. */
    function refreshCard() {
        card.hidden = card.querySelector('[data-getting-started-step]:not([hidden])') === null;
    }

    /** @param {HTMLElement|null} line @param {boolean} possible */
    function settle(line, possible) {
        if (!line) {
            return;
        }
        if (possible) {
            line.hidden = false;
        } else {
            line.remove();
        }
        refreshCard();
    }

    /** @param {HTMLElement} line @returns {boolean} */
    function pushPossible(line) {
        var subscriber = window.ScoutMagicPush;
        return !!subscriber && subscriber.isSupported(line.dataset.vapidPublicKey || '')
            && typeof Notification !== 'undefined' && Notification.permission === 'default';
    }

    /** @param {string} proposal @returns {boolean} */
    function presentedByWelcome(proposal) {
        return document.querySelector('#welcome-modal [data-welcome-proposal="' + proposal + '"]') !== null;
    }

    /** @returns {Promise<boolean>} */
    async function passkeyPossible() {
        var passkeys = window.ScoutMagicPasskeys;
        if (!passkeys?.isSupported()) {
            return false;
        }
        return passkeys.hasPlatformAuthenticator();
    }

    /**
     * The browser's own install prompt, kept from the moment it was
     * announced until the reader presses « Installer ». It can be shown
     * once only.
     *
     * @type {BeforeInstallPromptEvent|null}
     */
    var installPrompt = null;

    /** @param {HTMLElement} line @param {Event} event */
    function offerNativeInstall(line, event) {
        event.preventDefault();
        installPrompt = /** @type {BeforeInstallPromptEvent} */ (event);
        var button = line.querySelector('[data-getting-started-install]');
        if (button instanceof HTMLElement) {
            button.hidden = false;
        }
        settle(line, true);
    }

    /** @param {HTMLElement} line */
    async function install(line) {
        var prompt = installPrompt;
        if (!prompt) {
            return;
        }
        installPrompt = null;
        await prompt.prompt();
        var choice = await prompt.userChoice;
        if (choice.outcome === 'accepted') {
            settle(line, false);
            return;
        }
        // Dismissed: the prompt is spent, and the browser announces a new
        // one when it is ready to show it again.
        var button = line.querySelector('[data-getting-started-install]');
        if (button instanceof HTMLElement) {
            button.hidden = true;
        }
        line.hidden = !isIosSafari();
        refreshCard();
    }

    // iOS Safari is the one browser that defines `navigator.standalone`,
    // and false is its answer outside the installed application.
    /** @returns {boolean} */
    function isIosSafari() {
        return window.navigator.standalone === false;
    }

    /** @param {HTMLElement} line */
    function decideInstall(line) {
        if (isInstalledApplication()) {
            settle(line, false);
            return;
        }
        window.addEventListener('beforeinstallprompt', function (event) {
            offerNativeInstall(line, event);
        });
        window.addEventListener('appinstalled', function () {
            settle(line, false);
        });
        line.querySelector('[data-getting-started-install]')?.addEventListener('click', function () {
            void install(line);
        });
        if (isIosSafari()) {
            var help = line.querySelector('[data-getting-started-install-help]');
            if (help instanceof HTMLElement) {
                help.hidden = false;
            }
            settle(line, true);
        }
    }

    var installLine = step('install');
    if (installLine) {
        decideInstall(installLine);
    }

    var pushLine = step('push');
    settle(pushLine, !!pushLine && pushPossible(pushLine));

    var passkeyLine = step('passkey');
    var passkeyDecided = passkeyLine
        ? passkeyPossible().then(function (possible) {
            settle(passkeyLine, possible);
        })
        : Promise.resolve();

    // The installed application's welcome dialog (welcome-dialog.js) may
    // open on this same page with the same proposals. Whatever the reader
    // answers there — configured, « Plus tard », or a step that failed —
    // the line here would be stale until the next page, so each proposal
    // the dialog presents leaves the card. The next page reads the
    // server's answer again, which is where a refusal is remembered.
    void (window.ScoutMagicWelcome?.opened ?? Promise.resolve(false)).then(function (opened) {
        return passkeyDecided.then(function () {
            if (!opened) {
                return;
            }
            if (presentedByWelcome('push')) {
                settle(pushLine, false);
            }
            if (presentedByWelcome('passkey')) {
                settle(passkeyLine, false);
            }
        });
    });

    refreshCard();
}());
