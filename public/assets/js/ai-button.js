/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The site's one busy state for the icon-only AI button — window.ScoutMagicAiButton.
//
// The button is `partials/ai_button.html.twig`: a magic wand with no text, its
// wording in `title` and `aria-label`. While it works the wand is swapped for a
// spinner and the button is disabled, with a `data-busy` flag — never a
// `textContent` swap, which would delete the icon itself and leave an empty
// square that never came back. The news editor wrote this first; the rentals
// (#1836) and the clarification dialog need the same thing, so it lives here
// once instead of being copied beside each caller.
//
// Loaded by base.html.twig with the other site-wide toolboxes (api.js,
// toast.js, confirm.js) and precached by the service worker.
(function () {
    /**
     * @param {HTMLButtonElement|null} btn
     * @param {boolean} busy
     * @returns {void}
     */
    function setBusy(btn, busy) {
        if (!btn) return;
        btn.dataset.busy = busy ? '1' : '';
        btn.disabled = busy;
        const icon = btn.querySelector('i');
        if (icon) icon.className = busy ? 'spinner-border spinner-border-sm' : 'bi bi-magic';
    }

    /**
     * Enables or disables a button unless it is mid-request.
     *
     * NOT `btn?.dataset.busy !== '1'`: optional chaining yields undefined for
     * an absent button, and `undefined !== '1'` is TRUE, so the guard would
     * fall through and dereference null.
     *
     * @param {HTMLButtonElement|null} btn
     * @param {boolean} enabled
     * @returns {void}
     */
    function setEnabled(btn, enabled) {
        if (!btn || btn.dataset.busy === '1') {
            return;
        }
        btn.disabled = !enabled;
    }

    /** @type {any} */ (window).ScoutMagicAiButton = { setBusy: setBusy, setEnabled: setEnabled };
})();
