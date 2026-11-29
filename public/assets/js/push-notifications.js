/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// "Mon compte" push notification toggle (Core\Notification, Iteration 1).
// The toggle always reflects THIS device's actual subscription state
// (checked via PushManager.getSubscription() on load), never a stored
// preference — a different device always starts unsubscribed, per module
// spec. IIFE/var style matches public/assets/js/upload.js and friends.
//
// Subscribing and unsubscribing themselves live in
// /assets/js/push-subscribe.js, shared with the invitation the installed
// application offers (ARCHITECTURE.md §8.111). What is left here is the
// switch: which notice to show, and keeping the control honest about the
// device it describes.
(function () {
    var toggle = /** @type {HTMLInputElement | null} */ (document.getElementById('push-toggle'));
    if (!toggle) return;

    var unsupportedNotice = document.getElementById('push-unsupported-notice');
    var deniedNotice = document.getElementById('push-denied-notice');
    var errorNotice = document.getElementById('push-error-notice');
    var vapidPublicKey = toggle.dataset.vapidPublicKey || '';
    var push = window.ScoutMagicPush;

    function hideNotices() {
        [unsupportedNotice, deniedNotice, errorNotice].forEach(function (el) {
            if (el) el.classList.add('d-none');
        });
    }

    // public/assets/js/nav.js's delegated listener only reacts to a real
    // 'change' event; every .checked assignment below is programmatic
    // (async load, permission denied, save failure) and fires none, so
    // aria-checked would otherwise go stale for a screen reader.
    function syncAriaChecked() {
        if (window.ScoutMagicNav?.syncSwitchAriaChecked) {
            window.ScoutMagicNav.syncSwitchAriaChecked(toggle);
        }
    }

    /** @param {HTMLElement | null} notice */
    function revert(notice) {
        toggle.checked = false;
        syncAriaChecked();
        if (notice) notice.classList.remove('d-none');
    }

    if (!push?.isSupported(vapidPublicKey)) {
        toggle.disabled = true;
        if (unsupportedNotice) unsupportedNotice.classList.remove('d-none');
        return;
    }

    // Whether the SERVER still sends this account's notifications to THIS
    // browser (the list under the switch, issue #1531). A browser can hold
    // a subscription the server has dropped — « Déconnecter partout », a
    // password reset, or « Retirer » in that list, perhaps for this very
    // browser while another stays registered — and nothing reaches it any
    // more. The page lists the SHA-256 of each registered endpoint, never
    // an endpoint: this browser hashes its own and looks for it. A stale
    // subscription reads as off, and turning the switch on registers it
    // again.
    var title = document.getElementById('push-devices-title');
    var registeredHashes = title
        ? (title.dataset.pushDeviceHashes || '').split(' ').filter(function (h) { return h !== ''; })
        : null;
    var serverDeviceCount = title ? Number(title.dataset.pushDeviceCount || '0') : -1;

    /**
     * @param {string} text
     * @returns {Promise<string>} lower-case hex SHA-256
     */
    async function sha256Hex(text) {
        var digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
        return Array.from(new Uint8Array(digest), function (b) { return b.toString(16).padStart(2, '0'); }).join('');
    }

    /**
     * @param {PushSubscription | null} subscription
     * @returns {Promise<boolean>}
     */
    async function isRegisteredHere(subscription) {
        if (subscription === null) {
            return false;
        }
        if (registeredHashes === null) {
            return true;
        }
        if (typeof crypto === 'undefined' || !crypto.subtle) {
            // No way to hash here: the coarser rule, any device on record.
            return serverDeviceCount !== 0;
        }
        return registeredHashes.includes(await sha256Hex(subscription.endpoint));
    }

    // Reflect this device's real subscription state on load.
    push.currentSubscription()
        .then(isRegisteredHere)
        .then(function (registered) {
            toggle.checked = registered;
            syncAriaChecked();
        })
        .catch(function () {
            // Leave the toggle at its default (off) state — a transient SW
            // registration failure shouldn't block the rest of the page.
        });

    toggle.addEventListener('change', function () {
        hideNotices();
        if (toggle.checked) {
            void push.enable(vapidPublicKey).then(function (status) {
                if (status === 'denied') {
                    revert(deniedNotice);
                } else if (status !== 'enabled') {
                    revert(errorNotice);
                }
            });
        } else {
            void push.disable().then(function (status) {
                if (status === 'error' && errorNotice) {
                    errorNotice.classList.remove('d-none');
                }
            });
        }
    });
}());
