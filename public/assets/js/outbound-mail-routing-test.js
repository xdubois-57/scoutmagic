/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Tester une adresse », on Configuration > Courrier sortant > Acheminement
// (core/View/templates/config/outbound_mail/_routing_test.html.twig,
// issue #1831).
//
// The server does all the reasoning — the rule, the family, the order the
// relays would be tried in right now — through the very resolver the send
// path uses (Core\Mail\Transport\RoutingDiagnostic). This file only posts
// what was typed and lays the answer out: every string it receives,
// the domain typed included, reaches the DOM through textContent, never as
// HTML.
//
// The address goes in a JSON body, never in a URL, and nothing here keeps
// it: no storage, no history entry.
(function () {
    var form = /** @type {HTMLFormElement|null} */ (document.getElementById('routing-test-form'));
    var input = /** @type {HTMLInputElement|null} */ (document.getElementById('routing-test-address'));
    var submit = /** @type {HTMLButtonElement|null} */ (document.getElementById('routing-test-submit'));
    var output = document.getElementById('routing-test-output');
    var api = window.ScoutMagicApi;
    if (!form || !input || !submit || !output || !api) {
        return;
    }

    var INVALID = 'Saisissez une adresse e-mail ou un domaine.';
    var FAILED = 'Le test n’a pas pu aboutir. Réessayez dans un instant.';
    var CAVEAT = 'Un relais qui accepte le message ne garantit pas qu’il arrive en boîte de réception.';

    /**
     * @param {string} tag
     * @param {string} className
     * @param {string} [text]
     * @returns {HTMLElement}
     */
    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    /**
     * @param {string} message
     * @returns {void}
     */
    function showError(message) {
        output.replaceChildren(element('p', 'alert alert-danger small mt-2 mb-0', message));
    }

    /**
     * « Domaine x — famille Microsoft (domaine public connu). »
     *
     * @param {{domain: string, family: ?string, origin: string}} result
     * @returns {HTMLElement}
     */
    function summary(result) {
        var line = element('p', 'small mt-2 mb-2');
        line.append('Domaine ', element('code', '', result.domain), ' — ');
        if (result.family) {
            line.append('famille ', element('strong', '', result.family), ' (' + result.origin + ').');
        } else {
            line.append(result.origin + '.');
        }
        return line;
    }

    /**
     * One box per lane: its rule, the order right now, and the note when
     * the relay the rule designates cannot be tried first.
     *
     * @param {{label: string, rule: string, order: string[], note: ?string}} lane
     * @returns {HTMLElement}
     */
    function laneBox(lane) {
        var column = element('div', 'col');
        var box = element('div', 'border rounded p-2 h-100 d-flex flex-column gap-1');
        box.append(element('strong', '', lane.label), element('span', 'small', lane.rule));
        if (lane.order.length > 0) {
            box.append(
                element('span', 'small text-body-secondary', 'Ordre prévu maintenant :'),
                element('span', '', lane.order.map(function (name, index) {
                    return (index + 1) + '. ' + name;
                }).join(' → '))
            );
        }
        if (lane.note) {
            box.append(element('span', 'small text-warning-emphasis', lane.note));
        }
        column.append(box);
        return column;
    }

    /**
     * @param {any} result
     * @returns {void}
     */
    function showResult(result) {
        var grid = element('div', 'row row-cols-1 row-cols-md-3 g-2');
        (result.lanes || []).forEach(function (/** @type {any} */ lane) {
            grid.append(laneBox(lane));
        });
        output.replaceChildren(summary(result), grid, element('p', 'small text-body-secondary mt-2 mb-0', CAVEAT));
    }

    submit.disabled = false;

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        var address = input.value.trim();
        if (address === '') {
            showError(INVALID);
            return;
        }

        void api.withDisabled(submit, function () {
            return api.postJson(form.dataset.url || form.action, { address: address }).then(function (res) {
                if (res.ok && res.data && res.data.success) {
                    showResult(res.data);
                    return;
                }
                showError((res.data && res.data.error) || FAILED);
            });
        });
    });
})();
