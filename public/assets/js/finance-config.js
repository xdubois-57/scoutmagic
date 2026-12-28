/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Finance module configuration overview
// (modules/finance/views/config/index.html.twig): the « Zone de danger »
// alone — permanently deleting one account's movements, and archiving every
// receipt. Extracted from the template's inline <script> so the Vitest suite
// can exercise the production code directly
// (tests/js/finance-config.test.js).
//
// Both actions are irreversible, and both keep the two guards the page has
// always had: a yes/no question naming the action, then a typed
// « SUPPRIMER » the server re-checks (confirmation_text). Neither is a
// native dialog any more — window.ScoutMagicConfirm.ask/.prompt render the
// site's own modal in French with the danger styling design.md §7.5
// requires, where confirm()/prompt() showed the origin above the sentence
// and labelled their buttons in the browser's language.
//
// What happens next is written on the page (#danger-status) rather than in a
// toast: a deletion can outlast one.
//
// The fetch rides the site-wide ScoutMagicApi envelope, which also carries
// the CSRF token the file-local csrf() reader used to fetch. HTTP success
// (`res.ok`) and business success (`data.success`) stay strictly apart: a
// 500 error page is not JSON, and reading it as a completed deletion is
// exactly the class of bug that envelope exists to stop.
(function () {
    var movementsBtn = document.getElementById('danger-movements-btn');
    var receiptsBtn = document.getElementById('danger-receipts-btn');

    // A no-op on every other page of the site — both buttons used to be
    // dereferenced unconditionally and threw wherever they were absent.
    if (!movementsBtn && !receiptsBtn) {
        return;
    }

    var api = window.ScoutMagicApi;
    var status = document.getElementById('danger-status');
    var accountSelect = /** @type {HTMLSelectElement|null} */ (document.getElementById('danger-movements-account'));
    var busy = false;

    /**
     * What the danger zone is doing, kept on the page: a toast would be gone
     * before a slow deletion answers.
     *
     * @param {string} message plain text
     * @param {'info'|'success'|'warning'|'danger'} tone
     * @param {boolean} [spinning]
     * @returns {void}
     */
    function report(message, tone, spinning) {
        if (!status) {
            return;
        }
        status.className = 'd-block alert alert-' + tone + ' mt-3 mb-0';
        status.textContent = message;
        if (spinning) {
            var spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm me-2';
            spinner.setAttribute('aria-hidden', 'true');
            status.prepend(spinner);
        }
    }

    // A result left on screen would read as the newly picked account's.
    accountSelect?.addEventListener('change', function () {
        if (status) {
            status.className = '';
            status.textContent = '';
        }
    });

    /**
     * Greys the controls out for the time of the request only: disabling the
     * clicked button any earlier drops the keyboard focus before the dialog
     * can remember where to give it back.
     *
     * @param {boolean} value
     * @returns {void}
     */
    function setDisabled(value) {
        [movementsBtn, receiptsBtn, accountSelect].forEach(function (control) {
            if (control) {
                /** @type {HTMLButtonElement} */ (control).disabled = value;
            }
        });
    }

    /**
     * The failure line for one envelope: the server's own message when it
     * answered JSON. Without one (network lost, time limit, HTML error
     * page) nobody knows whether the deletion happened, and saying « erreur »
     * alone would invite a blind second try.
     *
     * @param {{ok: boolean, status: number, data: any}} res
     * @returns {string}
     */
    function errorMessage(res) {
        if (res.data) {
            return res.data.error || 'Erreur.';
        }
        return 'La réponse du serveur n’est pas arrivée : la suppression a peut-être eu lieu. '
            + 'Rechargez la page et vérifiez les données avant de recommencer.';
    }

    /**
     * What the server says it removed.
     *
     * @param {string} action
     * @param {any} data
     * @returns {string}
     */
    function successMessage(action, data) {
        // A count the server did not send is not a count of zero.
        if (action === 'delete_receipts') {
            return data.archived === undefined
                ? 'Suppression terminée.'
                : 'Suppression terminée : ' + data.archived + ' reçu(s) archivé(s).';
        }
        return data.deleted_movements === undefined || data.deleted_checkpoints === undefined
            ? 'Suppression terminée.'
            : 'Suppression terminée : ' + data.deleted_movements + ' mouvement(s) et '
                + data.deleted_checkpoints + ' solde(s) de référence supprimé(s).';
    }

    /**
     * Runs one danger-zone action, behind the typed confirmation the server
     * re-checks. An answer that is not exactly « SUPPRIMER » sends nothing:
     * a dismissed dialog (null) says nothing, a wrong word says so.
     *
     * @param {string} action
     * @param {Object} extra
     * @returns {Promise<void>}
     */
    async function executeDangerAction(action, extra) {
        var confirmationText = await window.ScoutMagicConfirm.prompt({
            message: 'Cette action est irréversible. Tapez SUPPRIMER pour confirmer :',
            confirmLabel: 'Supprimer',
            variant: 'danger'
        });
        if (confirmationText === null) {
            return;
        }
        if (confirmationText !== 'SUPPRIMER') {
            report('Rien n’a été supprimé : tapez exactement SUPPRIMER, en majuscules.', 'warning');
            return;
        }

        setDisabled(true);
        report('Suppression en cours…', 'info', true);
        var res = await api.postJson('/config/finance/danger', {
            action: action,
            confirmation_text: confirmationText,
            ...extra
        });

        if (res.data?.success) {
            report(successMessage(action, res.data), 'success');
        } else {
            report(errorMessage(res), 'danger');
        }
    }

    /**
     * One action at a time, from the first question to the server's answer.
     *
     * @param {HTMLElement} trigger the button clicked
     * @param {string} question
     * @param {string} action
     * @param {() => Object} extra
     * @returns {Promise<void>}
     */
    async function confirmAndRun(trigger, question, action, extra) {
        if (busy) {
            return;
        }
        // Read before the dialogs open: the account named by the question is
        // the one deleted.
        var target = extra();
        busy = true;
        try {
            var confirmed = await window.ScoutMagicConfirm.ask({
                message: question,
                confirmLabel: 'Supprimer'
            });
            if (confirmed) {
                await executeDangerAction(action, target);
            }
        } finally {
            busy = false;
            setDisabled(false);
            // Disabling the button took the focus from it.
            if (document.activeElement === document.body) {
                trigger.focus({ preventScroll: true });
            }
        }
    }

    movementsBtn?.addEventListener('click', function () {
        void confirmAndRun(
            movementsBtn,
            'Supprimer tous les mouvements de ce compte ? Cette action est irréversible.',
            'delete_movements',
            function () { return { account_id: Number.parseInt(accountSelect?.value || '', 10) }; }
        );
    });

    receiptsBtn?.addEventListener('click', function () {
        void confirmAndRun(
            receiptsBtn,
            'Supprimer (archiver) tous les reçus ? Cette action est irréversible.',
            'delete_receipts',
            function () { return {}; }
        );
    });
})();
