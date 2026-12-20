/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The carpool organiser's form (modules/covoiturage/views/organize/
// form.html.twig). Two helpers, and the form works without either: the
// server re-checks everything they show (Modules\Covoiturage\Service\
// CarpoolService).
//
// 1. **The place of the chosen events.** On every change of the event
//    picker (`search-picker:change`, public/assets/js/search-picker.js),
//    ask the server which places those events announce: fill the address
//    when it is still empty — with the point an event already has, rather
//    than looking it up again (#1894) — and warn when they disagree: a
//    carpool has one destination. The same answer carries the events'
//    dates, which fill the date fields still empty (issue #692), and the
//    events whose place is not the carpool's, asked again at every change
//    of the address or the point (#1894).
// 2. **The point** is the core's point picker (partials/point_picker.html.twig,
//    public/assets/js/point-picker.js, #1353): the pin, the address on the
//    map and the sentence under the address field all live there. This
//    script only tells it when the address was filled from the events, so
//    point-picker.js must load BEFORE it (form.html.twig, held by
//    Tests\Modules\Covoiturage\OrganizerMapStylesheetTest).
(function () {
    'use strict';

    /**
     * The place zone's two parts (#1894): the events that disagree among
     * themselves (« même destination », as before), and the events whose
     * place is not the carpool's — with the box that copies it to them.
     * Every rule is the server's (CarpoolLocationCheck): this only draws
     * what /covoiturage/organiser/lieux answered.
     *
     * @typedef {{id: number, title: string, location: string}} DivergingEvent
     * @typedef {{location: string, latitude: number, longitude: number, manual: boolean}} EventPoint
     * @typedef {{locations: string[], diverging: DivergingEvent[], blocked: string[],
     *   blocked_message: string, points: EventPoint[], has_point: boolean}} PlaceState
     */

    /**
     * @param {string} text
     * @returns {string}
     */
    function folded(text) {
        return String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .trim().replace(/\s+/g, ' ').toLowerCase();
    }

    /**
     * @param {HTMLElement} warning
     * @param {string} selector
     * @returns {HTMLElement|null}
     */
    function part(warning, selector) {
        return /** @type {HTMLElement|null} */ (warning.querySelector(selector));
    }

    /**
     * The events whose place differs, and the box that would update them.
     *
     * @param {HTMLElement} divergence
     * @param {PlaceState} state
     * @param {boolean} hasPoint
     * @param {boolean} changed
     */
    function showDivergence(divergence, state, hasPoint, changed) {
        var differs = state.diverging.length > 0;
        var several = state.locations.length > 1;
        divergence.classList.toggle('d-none', !differs);
        divergence.classList.toggle('mt-3', differs && several);
        var names = part(divergence, '[data-carpool-divergent-events]');
        var confirmed = /** @type {HTMLInputElement|null} */ (divergence.querySelector('[data-carpool-sync-ids]'));
        if (confirmed) {
            confirmed.value = state.diverging.map(function (event) { return String(event.id); }).join(',');
        }
        if (names) {
            names.textContent = state.diverging.map(function (event) {
                return '« ' + event.title + ' » (' + (event.location || 'sans localisation') + ')';
            }).join(', ');
        }
        var box = /** @type {HTMLInputElement|null} */ (divergence.querySelector('#carpool-sync-events'));
        var blocked = state.blocked.length > 0;
        if (box) {
            // Unchecked again whenever what it would copy changed: the
            // organiser confirms the destination they now see.
            if (changed || blocked || !differs) {
                box.checked = false;
            }
            box.disabled = blocked;
        }
        var refusal = part(divergence, '[data-carpool-sync-blocked]');
        if (refusal) {
            refusal.textContent = state.blocked_message || '';
            refusal.classList.toggle('d-none', !blocked);
        }
        part(divergence, '[data-carpool-sync-no-point]')?.classList.toggle('d-none', hasPoint);
    }

    /**
     * @param {HTMLElement} warning
     * @param {PlaceState} state
     * @param {boolean} hasPoint whether the carpool has a point right now
     * @param {boolean} changed the destination or the events changed since the box was last shown
     */
    function showPlace(warning, state, hasPoint, changed) {
        var mismatch = part(warning, '[data-carpool-mismatch]');
        var list = part(warning, '[data-carpool-locations]');
        var several = state.locations.length > 1;
        if (list) {
            list.textContent = several ? ' (' + state.locations.join(' ; ') + ')' : '';
        }
        // A page older than #1894 has no parts: the zone is the mismatch.
        if (mismatch) {
            mismatch.classList.toggle('d-none', !several);
        }

        var differs = state.diverging.length > 0;
        var divergence = part(warning, '[data-carpool-divergence]');
        if (divergence) {
            showDivergence(divergence, state, hasPoint, changed);
        }

        warning.classList.toggle('d-none', !several && !differs);
    }

    /**
     * @param {any} data the route's answer
     * @returns {PlaceState}
     */
    function placeState(data) {
        var ok = data?.success === true;
        return {
            locations: ok && Array.isArray(data.locations) ? data.locations : [],
            diverging: ok && Array.isArray(data.diverging) ? data.diverging : [],
            blocked: ok && Array.isArray(data.blocked) ? data.blocked : [],
            blocked_message: ok && typeof data.blocked_message === 'string' ? data.blocked_message : '',
            points: ok && Array.isArray(data.points) ? data.points : [],
            has_point: ok && data.has_point === true,
        };
    }

    /**
     * The events the page opened with: the search picker's `data-selected`
     * (core/View/templates/partials/search_picker.html.twig).
     *
     * @param {HTMLElement} picker
     * @returns {string[]}
     */
    function openingIds(picker) {
        try {
            var rows = JSON.parse(picker.dataset.selected || '[]');
            return Array.isArray(rows)
                ? rows.map(function (/** @type {{id: unknown}} */ row) {
                    var id = row?.id;
                    return typeof id === 'number' || typeof id === 'string' ? String(id) : '';
                }).filter(function (id) { return id !== ''; })
                : [];
        } catch {
            return [];
        }
    }

    /**
     * @param {any} handle the core picker's handle, or null without a map
     */
    function wireLocations(handle) {
        var picker = document.getElementById('carpool-events');
        var address = /** @type {HTMLInputElement|null} */ (document.getElementById('carpool-address'));
        var warning = document.getElementById('carpool-location-warning');
        if (!picker || !address || !warning) {
            return;
        }
        var addressField = address;
        var zone = warning;
        var lat = /** @type {HTMLInputElement|null} */ (document.querySelector('[data-point-picker-latitude]'));
        var lng = /** @type {HTMLInputElement|null} */ (document.querySelector('[data-point-picker-longitude]'));

        /** @type {string[]} the events chosen now — those the page opened with, until the picker says otherwise */
        var ids = openingIds(picker);
        /** The destination as it stands: the address and the point. */
        function place() {
            return folded(addressField.value)
                + '|' + (lat ? lat.value.trim() : '') + ',' + (lng ? lng.value.trim() : '');
        }
        var shownIds = part(zone, '[data-carpool-divergent-events]')?.dataset.ids || '';
        var shown = shownIds + '|' + ids.join(',') + '|' + place();
        /** The destination and the selection the box was last shown for. */
        var shownPlace = place();
        var shownSelection = ids.join(',');

        /**
         * Unchecks the box as soon as the destination or the selection it
         * was shown for changes, without waiting for the server: a form
         * sent in between must not carry an earlier consent (#1894).
         */
        function withdraw() {
            if (place() === shownPlace && ids.join(',') === shownSelection) {
                return;
            }
            var box = /** @type {HTMLInputElement|null} */ (zone.querySelector('#carpool-sync-events'));
            if (box) {
                box.checked = false;
            }
        }

        /**
         * The events' first place into an empty address, with the point an
         * event already has for that text rather than asking the map
         * service for it again (#1894).
         *
         * @param {PlaceState} state
         * @returns {boolean} whether the address was filled
         */
        function fillAddress(state) {
            if (addressField.value.trim() !== '' || state.locations.length === 0) {
                return false;
            }
            addressField.value = state.locations[0];
            var known = state.points.find(function (point) {
                return folded(point.location) === folded(addressField.value);
            });
            if (handle && known) {
                handle.place(known.latitude, known.longitude, known.manual === true);
            } else if (handle) {
                handle.locate();
            }
            return true;
        }

        var asked = 0;
        /** An events' fill not applied yet — a later refresh carries it on. */
        var fillPending = false;
        /**
         * @param {boolean} eventsChanged the picker's selection changed: fill
         *        what is still empty from the events
         */
        async function refresh(eventsChanged) {
            var mine = ++asked;
            fillPending = fillPending || eventsChanged;
            if (ids.length === 0) {
                showPlace(zone, placeState(null), true, true);
                return;
            }
            var query = 'ids=' + encodeURIComponent(ids.join(','))
                + '&address=' + encodeURIComponent(addressField.value.trim())
                + '&latitude=' + encodeURIComponent(lat ? lat.value.trim() : '')
                + '&longitude=' + encodeURIComponent(lng ? lng.value.trim() : '');
            var res = await window.ScoutMagicApi.getJson('/covoiturage/organiser/lieux?' + query);
            if (mine !== asked) {
                return;
            }
            var state = placeState(res.data);
            if (fillPending) {
                fillPending = false;
                fillDates(res.data?.success ? res.data.dates : null);
                if (fillAddress(state)) {
                    // The answer was for the empty address: ask again.
                    void refresh(false);
                    return;
                }
            }
            // Everything the box would copy: the events, the address and
            // the point — a pin moved is a new destination to confirm.
            var key = state.diverging.map(function (event) { return String(event.id); }).join(',')
                + '|' + ids.join(',') + '|' + place();
            var changed = key !== shown;
            shown = key;
            shownPlace = place();
            shownSelection = ids.join(',');
            // The server's answer counts the point the save adopts from an
            // event; the field covers an answer that did not come.
            showPlace(zone, state, state.has_point || (!!lat && lat.value.trim() !== ''), changed);
        }

        var pending = 0;
        /** A change of address or point, asked once it settles. */
        function later() {
            withdraw();
            clearTimeout(pending);
            pending = window.setTimeout(function () { void refresh(false); }, 300);
        }

        picker.addEventListener('search-picker:change', function (event) {
            var detail = /** @type {CustomEvent} */ (event).detail || {};
            ids = (detail.selected || []).map(function (/** @type {{id: number}} */ row) {
                return String(row.id);
            });
            withdraw();
            void refresh(true);
        });
        addressField.addEventListener('change', later);
        document.addEventListener('point-picker:change', later);
        lat?.addEventListener('change', later);
        lng?.addEventListener('change', later);
    }

    /**
     * The chosen events' dates, into the date fields still empty (issue
     * #692): the earliest start for the way there, the latest end for the
     * way back. A date somebody typed is never overwritten.
     *
     * @param {any} dates `{outbound, return}` as `Y-m-d`, or null
     */
    function fillDates(dates) {
        if (!dates) {
            return;
        }
        var pairs = /** @type {Array<[string, unknown]>} */ ([
            ['carpool-outbound', dates.outbound],
            ['carpool-return', dates.return],
        ]);
        pairs.forEach(function (pair) {
            var field = /** @type {HTMLInputElement|null} */ (document.getElementById(pair[0]));
            var value = typeof pair[1] === 'string' ? pair[1] : '';
            if (field?.value === '' && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
                field.value = value;
            }
        });
    }

    wireLocations(window.ScoutMagicPointPicker?.wire(
        /** @type {HTMLElement|null} */ (document.querySelector('[data-point-picker]'))
    ) || null);
})();
