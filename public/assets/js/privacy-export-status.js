/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Copie des données » of a data-subject request
// (core/View/templates/config/rgpd/request_copy.html.twig, chantier RGPD
// IT-11): while the copy is being prepared by the background task, asks
// the status route every few seconds and, once it is no longer under way,
// opens the page again — which then offers the download or says why it
// failed.
//
// Opened by its address, never reloaded: the page that shows the password
// is the answer to the preparation's POST, and reloading it would post the
// form again — a new copy, a new password.
//
// Both addresses are built here from the request's number (data-request-id,
// read as an integer): nothing the page holds is ever followed as a URL.
//
// The status route answers a state and a French label, nothing else: no
// name, no archive name, no password. Opening the page rather than drawing
// the button here keeps the download a plain form with its CSRF token,
// written by the server.
(function () {
    var box = document.getElementById('rgpd-copy-status');
    var requestId = box ? parseInt(box.getAttribute('data-request-id') || '', 10) : NaN;
    if (!box || !(requestId > 0) || box.getAttribute('data-under-way') !== '1') {
        return;
    }
    var pageUrl = '/config/rgpd/demandes/' + requestId + '/copie';
    var url = pageUrl + '/etat';
    var label = document.getElementById('rgpd-copy-status-label');
    var INTERVAL_MS = 4000;
    // An hour of asking at most: a task that never ran is the scheduler's
    // problem, and the page says to reload by hand.
    var MAX_ATTEMPTS = 900;
    var attempts = 0;

    /**
     * @param {unknown} data
     * @returns {data is {under_way: boolean, label: string}}
     */
    function isStatus(data) {
        return typeof data === 'object' && data !== null
            && typeof (/** @type {{under_way?: unknown}} */ (data)).under_way === 'boolean'
            && typeof (/** @type {{label?: unknown}} */ (data)).label === 'string';
    }

    /** @returns {void} */
    function ask() {
        attempts++;
        if (attempts > MAX_ATTEMPTS) {
            return;
        }
        void fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, cache: 'no-store' })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (data) {
                if (!isStatus(data)) {
                    window.setTimeout(ask, INTERVAL_MS);
                    return;
                }
                if (label) {
                    label.textContent = data.label;
                }
                if (data.under_way) {
                    window.setTimeout(ask, INTERVAL_MS);
                    return;
                }
                window.location.assign(pageUrl);
            })
            .catch(function () {
                window.setTimeout(ask, INTERVAL_MS);
            });
    }

    window.setTimeout(ask, INTERVAL_MS);
})();
