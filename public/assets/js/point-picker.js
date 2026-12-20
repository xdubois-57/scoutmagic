/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The core's point picker (#1353) — window.ScoutMagicPointPicker. It
// drives every `[data-point-picker]` that core/View/templates/partials/
// point_picker.html.twig renders, and the form works without it: what the
// form meant is read back on the server by Core\Geo\PointSubmission.
//
// Born in the carpool organiser's form (covoiturage-organize.js, #570,
// #642, #692) and moved to the core so that every form with a point — the
// carpool, a camps place — behaves the same:
//
// 1. **The point.** Without JavaScript the page shows two coordinate
//    fields. With it, a map comes above them — always, before any address
//    and with no point (#1678) — and both stay: the pin is placed with a
//    click or a touch, dragged, or typed in the fields, and the two follow
//    each other. Touching the pin makes it a human's point, which the
//    module locks (Core\Geo\GeoPointStore) until « Réinitialiser » gives it
//    back to the address — so does emptying both fields.
// 2. **The address on the map.** When the page names its address field
//    (`data-address-field`) — or several, composed into one line
//    (`data-address-fields`, below) — and a lookup route (`data-locate-url`),
//    leaving a field looks the address up through the page's own route (never
//    Nominatim from here: the CSP says `connect-src 'self'`). The map
//    centres on it and a fixed ring shows it; a pin nobody touched moves
//    there too, a hand-placed one stays where it is. A lookup that finds
//    nothing changes nothing on the map, but says so under the field
//    (`data-address-status`): « introuvable » when the map does not know
//    the address, « indisponible » when the lookup could not run or the
//    geocoding service did not answer (issue #1491). An
//    answer older than the last question is ignored.
//
// Nothing here knows a module: ids, routes and words all come from the
// partial's parameters. The map is drawn through the core's
// public/assets/js/map.js, the one script allowed to name the tile host.
(function () {
    'use strict';

    /**
     * @typedef {{locate: () => void, refresh: () => void,
     *   place: (latitude: number, longitude: number, isManual: boolean) => void}} PointPickerHandle
     */

    /** @type {WeakMap<HTMLElement, PointPickerHandle>} */
    var wired = new WeakMap();

    /**
     * A coordinate typed by hand, only when it is a whole decimal — a
     * comma for the decimal point, as a Belgian keyboard writes it.
     *
     * @param {string} value
     * @returns {number|null}
     */
    function typedCoordinate(value) {
        var text = String(value).trim();
        return /^-?\d+(?:[.,]\d+)?$/.test(text) ? Number.parseFloat(text.replace(',', '.')) : null;
    }

    /**
     * @param {any} a Leaflet LatLng
     * @param {[number, number]} b
     */
    function samePlace(a, b) {
        return Math.abs(a.lat - b[0]) < 1e-6 && Math.abs(a.lng - b[1]) < 1e-6;
    }

    /**
     * @param {HTMLInputElement|null} field a hidden field the page may lack
     * @param {string} text
     */
    function fill(field, text) {
        if (field) {
            field.value = text;
        }
    }

    /**
     * The element an id in a data attribute names, or null.
     *
     * @param {string|undefined} id
     * @returns {HTMLElement|null}
     */
    function byId(id) {
        return id ? document.getElementById(id) : null;
    }

    /**
     * The fields the address is read from, as groups: the values of one
     * group are joined by a space, the groups by « , » — a camps place's
     * « Rue du Tronquoy 4, 5340 Mozet, Belgique » from four fields, the
     * line Modules\Camps\Service\PlaceService::addressLine() writes, so
     * the server can tell which address an automatic pin was found for.
     * `data-address-fields` holds them as JSON (`[["a"], ["b", "c"]]`);
     * a single `data-address-field` is one group of one.
     *
     * @param {HTMLElement} box
     * @returns {HTMLInputElement[][]}
     */
    function addressGroups(box) {
        /** @type {unknown} */
        var ids = [];
        if (box.dataset.addressFields) {
            try {
                ids = JSON.parse(box.dataset.addressFields);
            } catch {
                ids = [];
            }
        } else if (box.dataset.addressField) {
            ids = [[box.dataset.addressField]];
        }
        if (!Array.isArray(ids)) {
            return [];
        }
        return ids.map(function (/** @type {unknown} */ group) {
            return (Array.isArray(group) ? group : [group])
                .map(function (/** @type {unknown} */ id) {
                    return /** @type {HTMLInputElement|null} */ (byId(typeof id === 'string' ? id : undefined));
                })
                .filter(function (/** @type {HTMLInputElement|null} */ field) {
                    return field !== null;
                });
        }).filter(function (/** @type {HTMLInputElement[]} */ group) {
            return group.length > 0;
        });
    }

    /**
     * @param {HTMLInputElement[][]} groups
     * @returns {string}
     */
    function addressLine(groups) {
        return groups.map(function (group) {
            return group.map(function (field) {
                return field.value.trim();
            }).filter(function (text) {
                return text !== '';
            }).join(' ');
        }).filter(function (text) {
            return text !== '';
        }).join(', ');
    }

    /**
     * The address a point the page opens with was found for.
     *
     * @param {HTMLInputElement|null} pointAddress
     * @param {HTMLInputElement[][]} groups
     */
    function savedPinAddress(pointAddress, groups) {
        if (pointAddress?.value) {
            return pointAddress.value;
        }
        return addressLine(groups);
    }

    /**
     * Wires one picker. Null when there is no map to offer — no Leaflet,
     * no map.js, or markup missing a piece: the coordinate fields stay,
     * and work.
     *
     * @param {HTMLElement} box
     * @returns {PointPickerHandle|null}
     */
    function build(box) {
        if (typeof L === 'undefined' || !window.ScoutMagicMap) {
            return null;
        }
        var mapBox = /** @type {HTMLElement|null} */ (box.querySelector('[data-point-picker-map-box]'));
        var mapElement = /** @type {HTMLElement|null} */ (box.querySelector('[data-point-picker-map]'));
        var resetButton = /** @type {HTMLButtonElement|null} */ (box.querySelector('[data-point-picker-reset-button]'));
        var automatic = /** @type {HTMLInputElement|null} */ (box.querySelector('[data-point-picker-automatic]'));
        var manualField = /** @type {HTMLInputElement|null} */ (box.querySelector('[data-point-picker-manual]'));
        var resetField = /** @type {HTMLInputElement|null} */ (box.querySelector('[data-point-picker-reset]'));
        var pointAddress = /** @type {HTMLInputElement|null} */ (box.querySelector('[data-point-picker-address]'));
        var origin = box.querySelector('[data-point-picker-origin]');
        var empty = box.querySelector('[data-point-picker-empty]');
        var lat = /** @type {HTMLInputElement|null} */ (box.querySelector('[data-point-picker-latitude]'));
        var lng = /** @type {HTMLInputElement|null} */ (box.querySelector('[data-point-picker-longitude]'));
        var addressFields = addressGroups(box);
        var hasAddress = addressFields.length > 0;
        var needs = /** @type {HTMLInputElement[]} */ ((box.dataset.addressNeeds || '').split(/\s+/)
            .map(function (id) { return byId(id); })
            .filter(function (field) { return field !== null; }));
        var addressStatus = byId(box.dataset.addressStatus);
        if (!mapBox || !mapElement || !resetButton || !lat || !lng) {
            return null;
        }
        var latField = lat;
        var lngField = lng;

        var pinLabel = box.dataset.pinLabel || 'Point sur la carte';
        var addressLabel = box.dataset.addressLabel || 'Adresse';

        /**
         * The sentence under the address field (issue #692): the lookup
         * used to fail in silence, and a venue name the map does not know
         * looked exactly like a lookup that never ran. Empty text hides it.
         *
         * @param {string} text
         */
        function sayAddress(text) {
            if (!addressStatus) {
                return;
            }
            addressStatus.textContent = text;
            addressStatus.classList.toggle('d-none', text === '');
        }

        var manual = box.dataset.manual === '1';
        var locateUrl = box.dataset.locateUrl || '';
        /** @type {any} the address's fixed marker, never draggable */
        var addressMarker = null;
        /** @type {any} */
        var marker = null;
        /** @type {[number, number]|null} */
        var addressPosition = null;
        /** The address an automatic pin was found for. */
        var pinAddress = '';

        // The map is always there (#1678) — before any address, and with
        // no point: the map.js fallback view, and no pin until somebody or
        // the address puts one. The two fields stay under it.
        mapBox.classList.remove('d-none');
        var openingLat = typedCoordinate(latField.value);
        var openingLng = typedCoordinate(lngField.value);
        var opening = openingLat !== null && openingLng !== null
            && Math.abs(openingLat) <= 90 && Math.abs(openingLng) <= 180
            ? /** @type {[number, number]} */ ([openingLat, openingLng])
            : null;
        /** @type {any} */
        var map = window.ScoutMagicMap.create(mapElement, opening ? { center: opening, zoom: 15 } : undefined);
        if (!map) {
            mapBox.classList.add('d-none');
            return null;
        }
        map.on('click', function (/** @type {any} */ event) {
            manual = true;
            pin([event.latlng.lat, event.latlng.lng]);
        });

        /**
         * What the bar under the map says: where the pin came from, or
         * that there is none — never blocking, a point is not required.
         */
        function sayPoint() {
            if (origin) {
                origin.textContent = manual ? 'Placé à la main' : 'Trouvé depuis l\'adresse';
                origin.classList.toggle('d-none', marker === null);
            }
            if (empty) {
                empty.classList.toggle('d-none', marker !== null);
            }
        }

        /**
         * @param {number|null} latitude
         * @param {number|null} longitude
         */
        function write(latitude, longitude) {
            latField.value = latitude === null ? '' : latitude.toFixed(6);
            lngField.value = longitude === null ? '' : longitude.toFixed(6);
            // « The point — present or absent — is the address's, not a
            // human's »: an automatic pin dropped for a stale address posts
            // empty coordinates that the server must not lock.
            fill(automatic, manual ? '0' : '1');
            fill(manualField, manual ? '1' : '0');
            // A human's pin after « Réinitialiser » is a human's again.
            if (manual) {
                fill(resetField, '0');
            }
            // The address this automatic pin was found for: a form sent
            // before the lookup of a new address answers still carries the
            // old pin, and the server must see it is not the new one.
            fill(pointAddress, manual ? '' : pinAddress);
            sayPoint();
            // For a page that follows the point (#1894: the carpool form
            // compares it with its events'), whatever moved it.
            box.dispatchEvent(new CustomEvent('point-picker:change', { bubbles: true }));
        }

        /** @param {[number, number]} position */
        function pin(position) {
            if (marker) {
                marker.setLatLng(position);
            } else {
                marker = L.marker(position, {
                    draggable: true,
                    title: pinLabel + ' — faites-le glisser pour le déplacer',
                    alt: pinLabel,
                }).addTo(map);
                marker.on('dragend', function () {
                    var moved = marker.getLatLng();
                    manual = true;
                    write(moved.lat, moved.lng);
                });
            }
            write(position[0], position[1]);
        }

        /** The address's marker: a fixed ring, unmistakable for the pin. */
        function markAddress(/** @type {[number, number]} */ position) {
            if (addressMarker) {
                addressMarker.setLatLng(position);
                return;
            }
            var label = document.createElement('span');
            label.className = 'visually-hidden';
            label.textContent = addressLabel;
            addressMarker = L.marker(position, {
                icon: L.divIcon({
                    className: 'point-picker-address-marker',
                    html: label.outerHTML,
                    iconSize: [18, 18],
                }),
                title: addressLabel,
                interactive: false,
                keyboard: false,
            }).addTo(map);
        }

        function forgetAddress() {
            addressPosition = null;
            if (addressMarker) {
                addressMarker.remove();
                addressMarker = null;
            }
        }

        /** The address, and the pin with it when they are apart. */
        function frame(/** @type {[number, number]} */ position) {
            if (marker && !samePlace(marker.getLatLng(), position)) {
                var here = marker.getLatLng();
                map.fitBounds([[here.lat, here.lng], position], { padding: [32, 32], maxZoom: 16 });
            } else {
                map.setView(position, 15);
            }
        }

        /**
         * @param {[number, number]} position
         * @param {boolean} keepPin the pin already belongs to this address
         */
        function placeAddress(position, keepPin) {
            addressPosition = position;
            markAddress(position);
            // A hand-placed pin stays where it is: the ring alone shows
            // where the address is.
            if (!manual && !keepPin) {
                pin(position);
            }
            frame(position);
        }

        function dropPin() {
            if (marker) {
                marker.remove();
                marker = null;
            }
            write(null, null);
        }

        /**
         * A pin nobody touched, found for an address the field no longer
         * holds, would be saved as the new address's point. Dropped, the
         * point goes back to the module's background task after saving.
         */
        function dropStalePin(/** @type {string} */ query) {
            if (manual || !marker || query === pinAddress) {
                return;
            }
            dropPin();
        }

        /**
         * Whether the address says enough to be looked up: with
         * `data-address-needs`, at least one of those fields must be
         * filled — a camps place gives a postal code or a city, as its
         * background task requires, so « Belgique » alone never pins the
         * middle of the country.
         */
        function addressIsEnough() {
            if (needs.length === 0) {
                return true;
            }
            return needs.some(function (field) {
                return field.value.trim() !== '';
            });
        }

        var asked = 0;
        /** @param {boolean} [opening] the page just opened: a saved pin of this address stays where it is */
        async function locate(opening) {
            if (!hasAddress) {
                return;
            }
            if (!locateUrl) {
                // Nothing can confirm the new address: an untouched pin
                // from the old one must not be saved as its point.
                dropStalePin(addressLine(addressFields));
                return;
            }
            var mine = ++asked;
            var query = addressLine(addressFields);
            if (query.length < 4 || !addressIsEnough()) {
                sayAddress('');
                forgetAddress();
                dropStalePin(query);
                return;
            }
            var res = await window.ScoutMagicApi.getJson(locateUrl + '?q=' + encodeURIComponent(query));
            if (mine !== asked) {
                return;
            }
            var data = res.data;
            if (data?.success && !data.found && data.reason === 'superseded') {
                // A newer request of this same person — another tab — is
                // the one that answers; this one changes nothing.
                return;
            }
            if (!data?.success || !data.found || !Number.isFinite(data.latitude) || !Number.isFinite(data.longitude)) {
                sayAddress(data?.success && data.reason !== 'unavailable'
                    ? 'Adresse introuvable sur la carte : vérifiez-la, ou placez le point à la main.'
                    : 'Service de recherche d’adresse indisponible pour l’instant : placez le point à la main.');
                // Nothing found, over quota, or off: an old address's ring
                // would now be a lie, and so would its untouched pin. A pin
                // for THIS address (the page just opened) stays.
                forgetAddress();
                dropStalePin(query);
                return;
            }
            sayAddress('');
            // Opening on a saved point of this very address: the lookup
            // shows the address, it does not re-place a point the form
            // would then save over the one already stored.
            var keepPin = opening === true && marker !== null && query === pinAddress;
            if (!manual) {
                pinAddress = query;
            }
            placeAddress([data.latitude, data.longitude], keepPin);
        }

        /**
         * « Réinitialiser » (#1678): a hand-placed point is abandoned for
         * the address's. The pin goes, the form says so (`point_reset`,
         * which the server reads as « lift the manual lock »), and the
         * address is looked up again: found, its point is the pin, as if
         * nobody had touched it; not found — or nothing to look up — no
         * pin, and the module's task tries again after saving. Pressed on
         * an automatic point, or on none, it does the same: harmless.
         */
        function resetPoint() {
            manual = false;
            pinAddress = '';
            fill(resetField, '1');
            dropPin();
            void locate();
        }

        var malformed = (latField.value.trim() !== '' || lngField.value.trim() !== '') && opening === null;
        if (malformed) {
            // A form shown again after the server refused what was typed —
            // « 50x », half a point: the fields stay as they were, for the
            // person to correct. Read as a number and pinned, the refused
            // value would be rewritten into one the next save takes. And it
            // is a person's: no lookup, on opening or later, puts an
            // automatic pin over what they have to correct.
            manual = true;
            fill(automatic, '0');
            fill(manualField, '1');
            fill(resetField, '0');
            fill(pointAddress, '');
            sayPoint();
        } else if (opening) {
            // A form shown again after a refusal says which address its
            // point was found for — perhaps not the one now in the field.
            // Otherwise a saved automatic point belongs to the saved address.
            pinAddress = savedPinAddress(pointAddress, addressFields);
            pin(opening);
        } else {
            sayPoint();
        }

        /**
         * Coordinates typed in the fields: a human's point, placed on the
         * map as a click would. Half a point waits for the other half;
         * both emptied is « Réinitialiser » — the same request the server
         * reads from two empty fields without the script.
         */
        function typed() {
            if (latField.value.trim() === '' && lngField.value.trim() === '') {
                resetPoint();
                return;
            }
            // A whole decimal or nothing: « 50x » is not 50. Left as typed,
            // it reaches Core\Geo\GeoPoint::fromInput(), which refuses it
            // with its own sentence.
            var typedLat = typedCoordinate(latField.value);
            var typedLng = typedCoordinate(lngField.value);
            if (typedLat === null || typedLng === null
                || Math.abs(typedLat) > 90 || Math.abs(typedLng) > 180) {
                return;
            }
            manual = true;
            pin([typedLat, typedLng]);
            map.setView([typedLat, typedLng], 15);
        }
        /**
         * The first keystroke in either field is a human's edit: a lookup
         * answering meanwhile moves the address ring, never the half the
         * person is typing.
         */
        function editing() {
            manual = true;
            fill(automatic, '0');
            fill(manualField, '1');
            fill(resetField, '0');
            fill(pointAddress, '');
        }
        latField.addEventListener('input', editing);
        lngField.addEventListener('input', editing);
        latField.addEventListener('change', typed);
        lngField.addEventListener('change', typed);

        resetButton.addEventListener('click', resetPoint);

        if (hasAddress) {
            // Asked once the address is left — never per keystroke
            // (Nominatim forbids autocompletion), and, for an address kept
            // in several fields, once focus leaves all of them rather than
            // on each: tabbing from the postal code to the city would
            // otherwise ask for every half-edited combination.
            var all = addressFields.flat();
            var dirty = false;
            var settle = function () {
                setTimeout(function () {
                    if (dirty && !all.includes(/** @type {HTMLInputElement} */ (document.activeElement))) {
                        dirty = false;
                        void locate();
                    }
                }, 0);
            };
            all.forEach(function (field) {
                field.addEventListener('change', function () {
                    dirty = true;
                    settle();
                });
                field.addEventListener('focusout', settle);
            });
            // On opening, only where a lookup can run: without one there is
            // nothing to confirm, and nothing to drop yet.
            if (locateUrl && addressLine(addressFields) !== '') {
                void locate(true);
            }
        }

        return {
            /** Look the address up again — a page that filled the field itself calls it. */
            locate: function () {
                void locate();
            },
            /**
             * Put the pin on a point the page already knows for the address
             * it just filled (#1894: a calendar event's), instead of looking
             * the address up again. A human's point (`isManual`) stays a
             * human's; otherwise the pin is the address's, as if the lookup
             * had found it. A pin a person placed here is never moved.
             *
             * @param {number} latitude
             * @param {number} longitude
             * @param {boolean} isManual
             */
            place: function (latitude, longitude, isManual) {
                if (manual || !Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                    return;
                }
                // A lookup still in flight was for an earlier address: its
                // answer must not replace the point given here.
                asked++;
                manual = isManual;
                pinAddress = manual ? '' : addressLine(addressFields);
                fill(resetField, '0');
                pin([latitude, longitude]);
                map.setView([latitude, longitude], 15);
            },
            /**
             * Tell the map its box changed size — a picker inside a block
             * the page shows later was drawn into nothing (Leaflet needs a
             * size to draw).
             */
            refresh: function () {
                map.invalidateSize();
                // The view the last lookup would have given, had the box
                // been visible: the address with the pin, or the pin alone.
                if (addressPosition) {
                    frame(addressPosition);
                } else if (marker) {
                    var here = marker.getLatLng();
                    map.setView([here.lat, here.lng], 15);
                }
            },
        };
    }

    /**
     * The handle of a picker, wiring it on first use. Null when the page
     * cannot draw a map.
     *
     * @param {HTMLElement|null} box
     * @returns {PointPickerHandle|null}
     */
    function wire(box) {
        if (!box) {
            return null;
        }
        var handle = wired.get(box);
        if (!handle) {
            // Not cached when the map could not be offered: a page whose
            // Leaflet or map.js came later asks again and gets one then.
            handle = build(box);
            if (handle) {
                wired.set(box, handle);
            }
        }
        return handle || null;
    }

    window.ScoutMagicPointPicker = { wire: wire };

    document.querySelectorAll('[data-point-picker]').forEach(function (box) {
        wire(/** @type {HTMLElement} */ (box));
    });
})();
