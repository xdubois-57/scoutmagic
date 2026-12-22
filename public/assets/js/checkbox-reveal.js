/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 *
 * Shows the fields a checkbox governs while it is checked, and hides them
 * while it is not. Any `<input type="checkbox" data-shows-when-checked="id">`
 * on any page is wired.
 *
 * A target the server renders hidden also carries `shown-without-js`
 * (app.css), or nobody could open it where no script runs.
 *
 * Display only: the hidden fields keep their values and are still posted, so
 * the server decides on the box itself what to read.
 */

/**
 * @param {HTMLInputElement} checkbox
 * @returns {void}
 */
export function wireReveal(checkbox) {
    const target = document.getElementById(checkbox.dataset.showsWhenChecked ?? '');
    if (!target) {
        return;
    }

    const sync = function () {
        target.classList.toggle('d-none', !checkbox.checked);
    };

    checkbox.addEventListener('change', sync);
    // Going back to the page, a browser may restore the box to another
    // state than the one the server rendered.
    globalThis.addEventListener('pageshow', sync);
    sync();
}

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('input[type="checkbox"][data-shows-when-checked]').forEach(function (checkbox) {
        wireReveal(/** @type {HTMLInputElement} */ (checkbox));
    });
});
