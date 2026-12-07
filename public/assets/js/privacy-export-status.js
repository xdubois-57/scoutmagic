/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Copie des données » of a data-subject request
// (core/View/templates/config/rgpd/request_copy.html.twig, chantier RGPD
// IT-11): while the copy is being prepared by the background task, asks
// the status route every few seconds and shows its label. Once the copy is
// no longer under way:
//
// - on the page that shows the archive's password (data-password-shown,
//   the answer to the preparation's POST), it NEVER leaves the page: the
//   password is shown once and the site forgets it as soon as the archive
//   is written, so leaving would lose it. It only reveals the link the
//   server rendered hidden (#rgpd-copy-continue, « J'ai noté le mot de
//   passe — voir la copie »), which the person follows themselves;
// - on any other rendering of the page, it opens the page again — which
//   then offers the download or says why it failed. Opened by its
//   address, never reloaded: reloading the POST's answer would post the
//   form again.
//
// After an hour of asking (MAX_ATTEMPTS) it stops, and never navigates:
// the label says the preparation is taking longer than expected, and the
// sentence the server rendered hidden (#rgpd-copy-slow) appears — with a
// plain link to the page when no password is shown; on the password page,
// #rgpd-copy-continue is revealed too. A copy nobody writes any more reads
// as failed once it is six hours old (PrivacyExport::isAbandoned()).
//
// The page's address is built here from the request's number
// (data-request-id, read as an integer): nothing the page holds is ever
// followed as a URL.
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
    var passwordShown = box.getAttribute('data-password-shown') === '1';
    var pageUrl = '/config/rgpd/demandes/' + requestId + '/copie';
    var url = pageUrl + '/etat';
    var label = document.getElementById('rgpd-copy-status-label');
    var INTERVAL_MS = 4000;
    // An hour of asking at most. Then giveUp(): the page says the
    // preparation is taking longer than expected and how to go on.
    var MAX_ATTEMPTS = 900;
    var SLOW_LABEL = 'Préparation plus longue que prévu';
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
    function finish() {
        if (!passwordShown) {
            window.location.assign(pageUrl);
            return;
        }
        var link = document.getElementById('rgpd-copy-continue');
        if (link) {
            link.hidden = false;
        }
    }

    /**
     * No more asking: says so, and shows the way on that the server
     * rendered hidden (#rgpd-copy-slow, with a plain link to the page when
     * no password is shown). Never navigates: not on the password page, and
     * not elsewhere either — opening the page again would only start
     * another hour of asking.
     *
     * @returns {void}
     */
    function giveUp() {
        if (label) {
            label.textContent = SLOW_LABEL;
        }
        ['rgpd-copy-spinner', 'rgpd-copy-waiting'].forEach(function (id) {
            var element = document.getElementById(id);
            if (element) {
                element.hidden = true;
            }
        });
        var slow = document.getElementById('rgpd-copy-slow');
        if (slow) {
            slow.hidden = false;
        }
        if (passwordShown) {
            var link = document.getElementById('rgpd-copy-continue');
            if (link) {
                link.hidden = false;
            }
        }
    }

    /** @returns {void} */
    function ask() {
        attempts++;
        if (attempts > MAX_ATTEMPTS) {
            giveUp();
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
                finish();
            })
            .catch(function () {
                window.setTimeout(ask, INTERVAL_MS);
            });
    }

    window.setTimeout(ask, INTERVAL_MS);
})();
