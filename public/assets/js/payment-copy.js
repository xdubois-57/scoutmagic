/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Copier l'IBAN » and « Copier la communication » on the payment page a
// payment e-mail links to (issue #1765).
//
// A parent paying from the phone the e-mail was read on cannot scan the
// QR on that same screen, so the two values a banking app asks for are
// one tap away instead. The value is the text of the element the button
// names (`data-payment-copy="<id>"`): what is copied is exactly what is
// shown, spaces of the grouped IBAN included — every Belgian banking app
// accepts them.
//
// Without the Clipboard API (an old browser, a page not served over
// HTTPS) the buttons are left hidden: the values are on the page to be
// selected by hand, and a button that does nothing is worse than none.
(function () {
    const buttons = /** @type {NodeListOf<HTMLButtonElement>} */ (
        document.querySelectorAll('button[data-payment-copy]')
    );
    const clipboard = navigator.clipboard;
    if (buttons.length === 0 || !clipboard || typeof clipboard.writeText !== 'function') {
        return;
    }

    /** @type {WeakMap<HTMLButtonElement, number>} */
    const restore = new WeakMap();

    buttons.forEach(function (button) {
        const label = button.textContent ?? '';
        button.hidden = false;

        button.addEventListener('click', function () {
            const source = document.getElementById(button.dataset.paymentCopy ?? '');
            const value = (source?.textContent ?? '').trim();
            if (value === '') {
                return;
            }

            clipboard.writeText(value).then(
                function () {
                    flash(button, 'Copié', label);
                },
                function () {
                    flash(button, 'Copie impossible : sélectionnez le texte', label);
                }
            );
        });
    });

    /**
     * Says what happened on the button itself for three seconds, then
     * puts its label back. A second click restarts the delay rather than
     * stacking two of them.
     *
     * @param {HTMLButtonElement} button
     * @param {string} message
     * @param {string} label
     */
    function flash(button, message, label) {
        button.textContent = message;
        const pending = restore.get(button);
        if (pending !== undefined) {
            window.clearTimeout(pending);
        }
        restore.set(
            button,
            window.setTimeout(function () {
                button.textContent = label;
                restore.delete(button);
            }, 3000)
        );
    }
})();
