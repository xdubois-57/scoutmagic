/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The counter of Membres › Sécurité de la connexion (issue #2261, decisions
// D7 and D9): what ticking or unticking a role does, before it is saved.
// Each box carries its role's row (StrongAuthRequirementService::tally());
// an account holds one role, so the rows of the boxes ticked add up. A box
// saved ticked and now unticked gives the link back to its `lifted` accounts.
// Without this script the counter shows the roles saved, and saving works.
(function () {
    document.querySelectorAll('form[data-strong-auth-requirement]').forEach(function (node) {
        const form = /** @type {HTMLFormElement} */ (node);
        const boxes = /** @type {HTMLInputElement[]} */ (
            Array.from(form.querySelectorAll('input[type="checkbox"][name="roles[]"]'))
        );
        const liftedLine = /** @type {HTMLElement|null} */ (form.querySelector('[data-lifted-line]'));

        /** @param {HTMLInputElement} box @param {string} key */
        function count(box, key) {
            return Number.parseInt(box.dataset[key] || '0', 10) || 0;
        }

        /** @param {string} key @param {number} value */
        function show(key, value) {
            const target = form.querySelector('[data-count="' + key + '"]');
            if (target) {
                target.textContent = String(value);
            }
        }

        function refresh() {
            let accounts = 0;
            let enforced = 0;
            let withoutPassword = 0;
            let lifted = 0;
            boxes.forEach(function (box) {
                if (box.checked) {
                    accounts += count(box, 'accounts');
                    enforced += count(box, 'enforced');
                    withoutPassword += count(box, 'withoutPassword');
                } else if (box.dataset.saved === '1') {
                    lifted += count(box, 'lifted');
                }
            });
            show('accounts', accounts);
            show('enforced', enforced);
            show('to_guide', accounts - enforced);
            show('without_password', withoutPassword);
            show('lifted', lifted);
            if (liftedLine) {
                liftedLine.hidden = lifted === 0;
            }
        }

        boxes.forEach(function (box) {
            box.addEventListener('change', refresh);
        });
        refresh();
    });
})();
