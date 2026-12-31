/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Connectez-vous d'un geste » (issue #2261, decision D15), the page
// between a sign-in and the page asked for. Whether the device can create a
// key (WebAuthn with user verification) is the browser's to say: when it
// cannot, the page goes straight on to where the sign-in was going, without
// asking anything. When it can, « Créer une clé sur cet appareil » runs the
// same registration as « Mon compte » (ScoutMagicPasskeys, passkey-register.js).
(function () {
    const card = /** @type {HTMLElement|null} */ (document.querySelector('[data-passkey-offer]'));
    if (!card) {
        return;
    }
    const continueTo = card.dataset.continueTo || '/';
    const passkeys = window.ScoutMagicPasskeys;

    /**
     * The sign-in again, after a page left open too long, goes back to the
     * page that was asked for: the registration's own `return` is
     * « Mon compte ». The sign-in then arms this offer again. Never this
     * page itself, which would only send itself on.
     *
     * @param {string} reauthUrl
     * @param {string} target
     * @returns {string}
     */
    function reauthTowards(reauthUrl, target) {
        // Any base: only the path and the query are kept.
        let path = new URL(target, 'https://site.invalid').pathname;
        while (path.endsWith('/')) {
            path = path.slice(0, -1);
        }
        if (path === '/connexion/cle-numerique') {
            return reauthUrl;
        }
        const url = new URL(reauthUrl, 'https://site.invalid');
        url.searchParams.set('return', target);

        return url.pathname + url.search + url.hash;
    }

    function goOn() {
        window.location.replace(continueTo);
    }

    if (!passkeys?.isSupported()) {
        goOn();
        return;
    }

    const createBox = /** @type {HTMLElement|null} */ (card.querySelector('[data-offer-create]'));
    const button = /** @type {HTMLButtonElement|null} */ (card.querySelector('[data-offer-create-button]'));
    const input = /** @type {HTMLInputElement|null} */ (card.querySelector('#passkey-offer-label'));
    const error = /** @type {HTMLElement|null} */ (card.querySelector('#passkey-offer-error'));
    const ask = /** @type {HTMLElement|null} */ (card.querySelector('[data-offer-step="ask"]'));
    const done = /** @type {HTMLElement|null} */ (card.querySelector('[data-offer-step="done"]'));

    /** @param {string} message */
    function say(message) {
        if (error) {
            error.textContent = message;
            error.hidden = message === '';
        }
    }

    void passkeys.hasPlatformAuthenticator().then(function (available) {
        if (!available) {
            goOn();
            return;
        }
        if (createBox) {
            createBox.hidden = false;
        }
    });

    button?.addEventListener('click', function () {
        const name = passkeys.readName(input, null);
        if (!name) {
            say('Donnez un nom à cette clé.');
            return;
        }
        say('');
        button.disabled = true;
        void passkeys.register(name).then(function (result) {
            button.disabled = false;
            if (result.status === 'registered') {
                if (ask) {
                    ask.hidden = true;
                }
                if (done) {
                    done.hidden = false;
                }
                return;
            }
            if (result.status === 'reauth' && result.reauthUrl) {
                window.location.assign(reauthTowards(result.reauthUrl, continueTo));
                return;
            }
            say(result.message ?? 'L\'enregistrement a échoué.');
        });
    });
})();
