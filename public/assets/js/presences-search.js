/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The presences module's one search field, on two pages: the staff's
// register (modules/presences/views/index.html.twig, wired at the bottom
// of this file) and the families' « Absences » page
// (views/absences.html.twig, wired by presences-absences.js through
// window.ScoutMagicPresencesSearch.attach()). The mechanics are shared;
// each page says only where to ask and how to draw the answer.
//
// ONE field for several kinds of thing — evenings and animés on the
// register; meetings, children and sections for a family — because
// somebody types what they have rather than choosing a mode first; the
// results are grouped by nature rather than mixed, so the answer is still
// readable. Same shape as the receipt-to-movement picker in finance: type,
// wait a beat, ask the server, click a result.
//
// It searches server-side rather than filtering in the browser: the
// animés' names are encrypted at rest and only ever decrypted there, so
// there is no list here to filter in the first place.
//
// The empty field ALREADY answers. A panel that opened empty would read
// as « you must know a syntax ».
(function () {
    'use strict';

    var DEBOUNCE_MS = 250;

    /**
     * @param {string} label
     * @returns {HTMLElement}
     */
    function heading(label) {
        var element = document.createElement('p');
        element.className = 'list-group-item bg-body-tertiary small text-body-secondary text-uppercase mb-0 py-1';
        element.textContent = label;
        return element;
    }

    /**
     * One result row. Built with createElement/textContent rather than
     * innerHTML: an event title and an animé's name are content somebody
     * typed, and a row assembled as an HTML string is how that becomes a
     * script tag (AGENTS.md § CodeQL).
     *
     * @param {string} url
     * @param {string} label
     * @param {string} trailing
     * @param {string} [tone]
     * @returns {HTMLAnchorElement}
     */
    function row(url, label, trailing, tone) {
        var link = document.createElement('a');
        // Validated at the sink, not trusted for having come from our own
        // route: only a path the SERVER produced — absolute, a single
        // slash — is ever followed, so nothing this panel renders can put
        // a `javascript:` scheme on an href. Same rule as the help
        // assistant's own page links.
        link.href = typeof url === 'string' && url.startsWith('/') && !url.startsWith('//')
            ? url
            : '#';
        link.className = 'list-group-item list-group-item-action d-flex align-items-center gap-2';

        var name = document.createElement('span');
        name.className = 'flex-grow-1 text-truncate';
        name.textContent = label;
        link.appendChild(name);

        var badge = document.createElement('span');
        badge.className = 'flex-shrink-0 small' + (tone ? ' fw-semibold text-' + tone : ' text-body-secondary');
        badge.textContent = trailing;
        link.appendChild(badge);

        return link;
    }

    /**
     * Wire one search field: ask `options.url(query)` on focus and, after
     * a beat, on typing; hand a successful answer to `options.render`,
     * which appends its groups to the panel and says whether it found
     * anything — `options.emptyText` is shown when it did not.
     *
     * @param {{
     *     container: HTMLElement,
     *     input: HTMLInputElement,
     *     panel: HTMLElement,
     *     url: (query: string) => string,
     *     render: (results: any, panel: HTMLElement) => boolean,
     *     emptyText: string
     * }} options
     */
    function attach(options) {
        var api = window.ScoutMagicApi;
        var container = options.container;
        var input = options.input;
        var panel = options.panel;
        if (!api) {
            return;
        }

        function close() {
            panel.classList.add('d-none');
            panel.replaceChildren();
        }

        /**
         * @param {any} results
         */
        function show(results) {
            panel.replaceChildren();
            if (!options.render(results, panel)) {
                var empty = document.createElement('p');
                empty.className = 'list-group-item text-body-secondary mb-0';
                empty.textContent = options.emptyText;
                panel.appendChild(empty);
            }
            panel.classList.remove('d-none');
        }

        // Two searches can be open at once — a focus fires one while a
        // debounced keystroke is still in flight — and on a slow
        // connection the earlier one can answer last. Only the newest
        // request may paint the panel, or somebody taps a row belonging to
        // a query the field no longer holds.
        var newestRequest = 0;

        function run() {
            var token = ++newestRequest;

            return api.getJson(options.url(input.value)).then(function (res) {
                if (token !== newestRequest) {
                    return;
                }
                if (!res.data?.success) {
                    close();
                    return;
                }
                show(res.data);
            });
        }

        input.addEventListener('input', api.debounce(run, DEBOUNCE_MS));
        input.addEventListener('focus', function () {
            if (panel.classList.contains('d-none')) {
                void run();
            }
        });

        // A panel floating over the page has to be closable without
        // picking anything, or it sits on top of what is underneath it.
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                close();
            }
        });
        document.addEventListener('click', function (event) {
            if (!container.contains(/** @type {Node} */ (event.target))) {
                close();
            }
        });
    }

    window.ScoutMagicPresencesSearch = { attach: attach, heading: heading, row: row };

    // ---- The staff's register ------------------------------------------

    var registerContainer = /** @type {HTMLElement|null} */ (document.getElementById('presences-search'));
    var registerInput = /** @type {HTMLInputElement|null} */ (document.getElementById('presences-search-input'));
    var registerPanel = /** @type {HTMLElement|null} */ (document.getElementById('presences-search-results'));

    // A no-op on every other page of the site.
    if (!registerContainer || !registerInput || !registerPanel) {
        return;
    }

    var sectionId = registerContainer.dataset.sectionId || '';

    /**
     * @param {string} stored a `YYYY-MM-DD` date as the column holds it
     */
    function frenchDate(stored) {
        var parts = String(stored).split('-');
        return parts.length === 3 ? parts[2] + '/' + parts[1] + '/' + parts[0] : String(stored);
    }

    attach({
        container: registerContainer,
        input: registerInput,
        panel: registerPanel,
        emptyText: 'Aucun résultat.',
        url: function (query) {
            return '/chefs/presences/recherche?section=' + encodeURIComponent(sectionId)
                + '&q=' + encodeURIComponent(query);
        },
        render: function (results, panel) {
            var events = results.events || [];
            var animes = results.animes || [];

            if (events.length > 0) {
                panel.appendChild(heading('Évènements'));
                events.forEach(function (event) {
                    panel.appendChild(row(
                        event.url,
                        event.title + ' — ' + frenchDate(event.date),
                        event.pointed ? event.rate + ' %' : 'non pointé'
                    ));
                });
            }

            if (animes.length > 0) {
                panel.appendChild(heading('Animés'));
                animes.forEach(function (anime) {
                    panel.appendChild(row(anime.url, anime.name, anime.rate + ' %', anime.tone));
                });
            }

            return events.length + animes.length > 0;
        }
    });
})();
