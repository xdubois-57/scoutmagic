/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 *
 * « Suivre les paiements via le site » (issue #1355, D11): saved the moment
 * it changes, without reloading, answered with the usual toast — the shape
 * of notification-preferences.js. Nothing else about the money is sent.
 *
 * On a refusal, an error page or a lost network the switch goes back to
 * the state the server reports as STORED, or to what it was before the
 * click when the server said nothing: a switch showing a state that was
 * never saved is the one thing this must not leave behind.
 */

/**
 * The state the switch must show once the server has answered.
 *
 * @param {boolean} requested what the click asked for
 * @param {{status: number, data: any}} res the ScoutMagicApi.postJson envelope
 * @returns {{checked: boolean, ok: boolean, message: string}}
 */
export function settledState(requested, res) {
    const data = res.data ?? null;
    if (data?.success === true) {
        return {
            checked: data.enabled === true,
            ok: true,
            message: typeof data.message === 'string' ? data.message : 'Enregistré.',
        };
    }

    const stored = data && typeof data.enabled === 'boolean' ? data.enabled : !requested;

    return { checked: stored, ok: false, message: failureMessage(res.status, data) };
}

/**
 * What the toast says when the state was not saved: the network, the
 * server's own words, or a generic refusal when it gave none.
 *
 * @param {number} status the HTTP status, 0 when nothing answered
 * @param {any} data the decoded answer, null when there was none
 * @returns {string}
 */
function failureMessage(status, data) {
    if (status === 0) {
        return 'Erreur réseau.';
    }
    if (data && typeof data.error === 'string') {
        return data.error;
    }
    return "Erreur lors de l'enregistrement.";
}

/**
 * Shows the parts of the « Paiements » card that belong to the state the
 * switch now shows, and hides the others (#1429 review). The page renders
 * both explanations — and the account, only meaningful while tracking is
 * on — and the switch saves without reloading, so without this the card
 * would keep describing the state it was loaded in.
 *
 * @param {boolean} tracked
 * @param {ParentNode} card
 * @returns {void}
 */
export function showCardFor(tracked, card) {
    card.querySelectorAll('[data-payments-when]').forEach(function (element) {
        const part = /** @type {HTMLElement} */ (element);
        part.hidden = (part.dataset.paymentsWhen === 'on') !== tracked;
    });
}

/**
 * Wires one switch.
 *
 * @param {HTMLInputElement} toggle
 * @returns {void}
 */
export function wireTrackingSwitch(toggle) {
    /**
     * Sets the switch and keeps its aria-checked with it. nav.js only syncs
     * aria-checked on a real `change` event, and setting `.checked` from
     * code fires none: without this, a refused save would read unchecked
     * on screen while still announcing « coché » (SonarCloud Web:S6807).
     *
     * @param {boolean} checked
     */
    function show(checked) {
        toggle.checked = checked;
        window.ScoutMagicNav?.syncSwitchAriaChecked?.(toggle);
        showCardFor(checked, toggle.closest('.card') ?? document);
    }

    const url = toggle.dataset.paymentsTracking;
    if (!url) {
        return;
    }

    toggle.addEventListener('change', function () {
        const requested = toggle.checked;
        const api = window.ScoutMagicApi;
        if (!api) {
            show(!requested);
            return;
        }
        toggle.disabled = true;
        void api.postJson(url, { enabled: requested }).then(function (res) {
            const settled = settledState(requested, res);
            show(settled.checked);
            toggle.disabled = false;
            window.ScoutMagicToast?.show(settled.message, { variant: settled.ok ? 'success' : 'error' });
        });
    });
}

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('input[data-payments-tracking]').forEach(function (element) {
        wireTrackingSwitch(/** @type {HTMLInputElement} */ (element));
    });
});
