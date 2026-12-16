/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Budget IA » card of the AI configuration page
// (modules/llm_connector/views/config/index.html.twig, #1835): the daily
// call cap saves itself the moment it changes — no button, like the other
// independent controls of the site (design.md §7.13) — and the counter, the
// progress bar and the « plafond atteint » notice are redrawn from the
// server's own answer, never from what was typed. Consumption is the
// server's: saving a cap only moves the ceiling.
(function () {
    var card = document.getElementById('llm-budget');
    var input = /** @type {HTMLInputElement|null} */ (document.getElementById('llm-budget-cap'));
    if (!card || !input) return;

    var api = window.ScoutMagicApi;
    var url = card.dataset.budgetUrl || '/config/llm/budget';
    var saved = input.value;

    /**
     * @param {string} selector
     * @returns {HTMLElement|null}
     */
    function part(selector) {
        return /** @type {HTMLElement|null} */ (card ? card.querySelector(selector) : null);
    }

    /**
     * Redraws the figures from the server's snapshot. Text only
     * (textContent): nothing from the answer is ever parsed as HTML.
     *
     * @param {{available: boolean, used: number, cap: number, percent: number, exhausted: boolean, resets_at: string}} budget
     */
    function render(budget) {
        var summary = part('[data-budget-summary]');
        var progress = /** @type {HTMLProgressElement|null} */ (part('[data-budget-progress]'));
        if (summary) {
            summary.textContent = budget.available
                ? budget.used + ' / ' + budget.cap + ' appels aujourd\'hui'
                : 'Compteur indisponible : aucune requête n’est envoyée au fournisseur tant qu’il ne répond pas.';
        }
        if (progress) {
            progress.value = budget.percent;
            progress.textContent = budget.percent + ' %';
            progress.classList.toggle('d-none', !budget.available);
        }
        var exhausted = part('[data-budget-exhausted]');
        if (exhausted) {
            exhausted.classList.toggle('d-none', !budget.exhausted);
            exhausted.classList.toggle('d-block', budget.exhausted);
        }
        var resets = part('[data-budget-resets]');
        if (resets) {
            resets.textContent = budget.resets_at;
        }
        saved = String(budget.cap);
        input.value = saved;
    }

    /** @param {string} message */
    function fail(message) {
        window.ScoutMagicToast.show(message, { variant: 'error' });
        input.value = saved;
    }

    input.addEventListener('change', function () {
        var value = input.value.trim();
        if (value === saved) return;
        // The same rule the server applies; the server stays the judge.
        if (!/^[1-9]\d{0,8}$/.test(value)) {
            fail('Le plafond doit être un nombre entier strictement positif (par exemple 1000).');
            return;
        }
        api.withDisabled(input, function () {
            return api.postJson(url, { cap: value });
        }).then(function (res) {
            if (res.ok && res.data?.success === true && res.data.budget) {
                render(res.data.budget);
                window.ScoutMagicToast.show('Enregistré.', { variant: 'success' });
                return;
            }
            fail(res.data?.error || 'Erreur : réponse serveur invalide.');
        }).catch(function () {
            fail('Erreur : réponse serveur invalide.');
        });
    });
})();
