/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Configuration > Comptes superadmin (core/View/templates/config/
// super_admins.html.twig): the actif/inactif switch on each row.
//
// One independent control, so it saves on change with a toast and no
// button (design.md §7.13) — the page says so once, next to the list,
// because a visitor cannot tell the two saving shapes apart by looking.
//
// The switch does NOT decide anything. The server refuses deactivating
// the last usable super admin, and refuses anyone deactivating
// themselves; this file only reports what came back and puts the switch
// where the server left it. A refusal that only greyed a control out
// would be no refusal at all. The row the visitor cannot act on shows a
// disabled switch without the class this file binds to, so nothing is
// ever sent from it — and the server refuses the change regardless.
//
// The « Actif » control is a role="switch" checkbox. Bootstrap's switch is
// purely visual, so the aria-checked a screen reader announces is the
// page's own responsibility: Twig renders it once at load, nav.js's
// delegated listener keeps it in step with real user interaction, and a
// revert done in code here fires no 'change' event at all — which is
// exactly the case a refusal produces. So this file syncs it itself on
// that path, or a screen reader would keep announcing the state the
// server just refused (same reason config-badges.js does).
(function () {
    var api = window.ScoutMagicApi;

    /**
     * @param {HTMLInputElement} control
     * @returns {void}
     */
    function syncAriaChecked(control) {
        if (window.ScoutMagicNav?.syncSwitchAriaChecked) {
            window.ScoutMagicNav.syncSwitchAriaChecked(control);
        }
    }

    /** @type {NodeListOf<HTMLInputElement>} */
    var switches = document.querySelectorAll('.super-admin-active-toggle');

    // A no-op on every other page of the site.
    if (!switches.length) {
        return;
    }

    /**
     * Reflects the row's state in its dimming — the switch is the only
     * written state left on the row (issue #744 removed the badge).
     *
     * @param {HTMLInputElement} control
     * @param {boolean} isActive
     * @returns {void}
     */
    function paintRow(control, isActive) {
        var row = control.closest('tr');
        if (row) {
            row.classList.toggle('opacity-50', !isActive);
        }
    }

    switches.forEach(function (control) {
        control.addEventListener('change', function () {
            var wanted = control.checked;

            void api.withDisabled(control, function () {
                return api.postJson('/config/superadmins/toggle-active', {
                    user_account_id: control.dataset.accountId,
                    is_active: wanted
                });
            }).then(function (res) {
                if (res.data?.success) {
                    paintRow(control, wanted);
                    window.ScoutMagicToast.show(
                        res.data?.message || 'Modification enregistrée.',
                        { variant: 'success' }
                    );
                    return;
                }

                // The server said no — or never answered. Either way the
                // switch goes back to what it was, because the screen
                // must not keep claiming a change that did not happen.
                control.checked = !wanted;
                syncAriaChecked(control);
                paintRow(control, !wanted);

                // A reactivation from a session older than ten minutes
                // (issue #1531): the login page, in « confirmez votre
                // identité » mode, says why and brings the reader back.
                var reauthUrl = res.data?.reauth_url;
                if (typeof reauthUrl === 'string' && reauthUrl.startsWith('/') && !reauthUrl.startsWith('//')) {
                    window.location.assign(reauthUrl);
                    return;
                }

                window.ScoutMagicToast.show(
                    res.status === 0
                        ? 'Erreur réseau.'
                        : res.data?.error || "Le compte n'a pas pu être modifié.",
                    { variant: 'error' }
                );
            });
        });
    });
})();
