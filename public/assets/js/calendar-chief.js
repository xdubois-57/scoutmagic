/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Chief calendar page (modules/calendar/views/chief.html.twig): the
// add/edit event dialog opened from the month grid, its create/update
// submit and its delete action. Extracted from the template's inline
// <script> so the Vitest suite can exercise the production code directly
// (tests/js/calendar-chief.test.js and
// tests/js/calendar-chief-retro-link-order.test.js).
//
// The event defaults the dialog pre-fills come from the server through
// the `calendar-chief-data` JSON island the template renders, read with
// ScoutMagicApi.pageData() — data to the parser rather than code, which
// is what a page-scoped `|json_encode|raw` should become once the script
// it feeds lives in a real file.
//
// Fetches ride the site-wide ScoutMagicApi envelope ({ok, status, data}),
// which also owns the CSRF token this file used to read through a local
// csrf() helper. `ok` is HTTP-level only: the business verdict is
// `data.success`, and the two are deliberately kept apart — an HTML 500
// page arrives as data:null, i.e. a failure whose message is a French line
// of ours rather than the "undefined" the old `data.error` read printed.
//
// The one native confirmation is gone: deleting an event asks through
// window.ScoutMagicConfirm (design.md §7.5).
(function () {
    var eventModalEl = document.getElementById('eventModal');
    var form = /** @type {HTMLFormElement|null} */ (document.getElementById('event-form'));
    // No-op on any page that is not this one.
    if (!eventModalEl || !form) return;

    var api = window.ScoutMagicApi;

    var idInput = /** @type {HTMLInputElement} */ (document.getElementById('event-id'));
    var titleInput = /** @type {HTMLInputElement} */ (document.getElementById('event-title'));
    var calendarSelect = /** @type {HTMLSelectElement} */ (document.getElementById('event-calendar'));
    var startDateInput = /** @type {HTMLInputElement} */ (document.getElementById('event-start-date'));
    var endDateInput = /** @type {HTMLInputElement} */ (document.getElementById('event-end-date'));
    var startTimeInput = /** @type {HTMLInputElement} */ (document.getElementById('event-start-time'));
    var endTimeInput = /** @type {HTMLInputElement} */ (document.getElementById('event-end-time'));
    var locationInput = /** @type {HTMLInputElement} */ (document.getElementById('event-location'));
    var descriptionInput = /** @type {HTMLTextAreaElement} */ (document.getElementById('event-description'));
    // The shared modal embed names its title '{id}-title'.
    var modalTitle = document.getElementById('eventModal-title');
    var submitBtn = /** @type {HTMLButtonElement} */ (document.getElementById('event-form-submit'));
    /** @type {{content: string, token: string}|null} */
    var creationToken = null;
    var deleteBtn = /** @type {HTMLButtonElement} */ (document.getElementById('event-form-delete'));
    var errorBox = document.getElementById('event-form-error');
    var retroAutoCreateWrap = document.getElementById('event-retro-auto-create-wrap');
    var retroAutoCreateInput = /** @type {HTMLInputElement} */ (document.getElementById('event-retro-auto-create'));
    var retroLinkWrap = document.getElementById('event-retro-link-wrap');
    var retroLinkAnchor = /** @type {HTMLAnchorElement} */ (document.getElementById('event-retro-link'));

    // The location's point (#1894): a map button right of the field opens
    // #eventMapModal. The choice lives in `point` until the event is saved —
    // confirming the map changes this form only, cancelling it keeps the
    // previous choice, and cancelling the event dialog saves nothing.
    var mapButton = document.getElementById('event-location-map');
    var pointStatus = document.getElementById('event-point-status');
    var mapModalEl = document.getElementById('eventMapModal');
    var mapTemplate = /** @type {HTMLTemplateElement|null} */ (document.getElementById('event-map-template'));
    var mapSlot = document.getElementById('event-map-slot');
    var mapLocation = /** @type {HTMLInputElement|null} */ (document.getElementById('event-map-location'));
    var mapLocationText = document.getElementById('event-map-location-text');
    var mapStatus = document.getElementById('event-map-status');
    var mapConfirm = document.getElementById('event-map-confirm');

    var pageData = window.ScoutMagicApi.pageData('calendar-chief-data') || {};
    var defaultTitle = pageData.defaultTitle || '';
    var defaultStartTime = pageData.defaultStartTime || '';
    var defaultEndTime = pageData.defaultEndTime || '';
    var defaultLocation = pageData.defaultLocation || '';
    var defaultCalendarId = pageData.defaultCalendarId == null ? null : pageData.defaultCalendarId;
    // The calendars this account may WRITE to — a subset of what the grid
    // shows, since an animateur sees the whole unit but files events only
    // in their own sections. The server refuses either way; this keeps the
    // dialog from opening on an event it could never save.
    var editableCalendarIds = (pageData.editableCalendarIds || []).map(Number);

    /**
     * @param {string|number|null|undefined} calendarId
     * @returns {boolean}
     */
    function isEditableCalendar(calendarId) {
        return calendarId != null && editableCalendarIds.includes(Number(calendarId));
    }

    var modal = window.bootstrap ? new window.bootstrap.Modal(eventModalEl) : null;
    var mapModal = window.bootstrap && mapModalEl ? new window.bootstrap.Modal(mapModalEl) : null;

    /**
     * The six fields of the core's point picker, as the event form will post
     * them (Core\Geo\PointSubmission reads them back).
     *
     * @typedef {{latitude: string, longitude: string, automatic: string,
     *   address: string, manual: string, reset: string}} EventPoint
     */

    /** @returns {EventPoint} */
    function noPoint() {
        return { latitude: '', longitude: '', automatic: '0', address: '', manual: '0', reset: '0' };
    }

    /** @type {EventPoint} */
    var point = noPoint();

    /**
     * Close enough to the server's TextNormalizerService::placeKey() for a
     * sentence: the server decides, this only announces.
     *
     * @param {string} text
     * @returns {string}
     */
    function fold(text) {
        return String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .trim().replace(/\s+/g, ' ').toLowerCase();
    }

    /**
     * The sentence under the location field: whether the event has a point,
     * where it comes from — and that a point found for ANOTHER text will not
     * be kept, rather than letting it be saved in silence.
     *
     * @returns {void}
     */
    function describePoint() {
        if (!pointStatus) return;
        var text;
        if (point.latitude === '' || point.longitude === '') {
            text = 'Aucun point sur la carte.';
        } else if (point.automatic === '1' && fold(point.address) !== fold(locationInput.value)) {
            text = 'Le point trouvé correspondait à une autre localisation : il ne sera pas gardé. '
                + 'Rouvrez la carte pour en placer un.';
        } else {
            var where = ' (' + point.latitude + ', ' + point.longitude + ').';
            text = point.automatic === '1'
                ? 'Point trouvé depuis la localisation' + where
                : 'Point placé sur la carte' + where;
        }
        pointStatus.textContent = text;
    }

    /**
     * @param {DOMStringMap} dataset a grid bar's data-* attributes
     * @returns {EventPoint}
     */
    function savedPoint(dataset) {
        var latitude = dataset.latitude || '';
        var longitude = dataset.longitude || '';
        if (latitude === '' || longitude === '') return noPoint();
        var manual = dataset.pointManual === '1';
        return {
            latitude: latitude,
            longitude: longitude,
            automatic: manual ? '0' : '1',
            // An automatic point is the saved text's: the dialog compares it
            // with the text as it is now.
            address: manual ? '' : (dataset.location || ''),
            manual: manual ? '1' : '0',
            reset: '0'
        };
    }

    /**
     * @param {Element} box
     * @param {string} selector
     * @returns {HTMLInputElement|null}
     */
    function field(box, selector) {
        return /** @type {HTMLInputElement|null} */ (box.querySelector(selector));
    }

    /** @returns {HTMLElement|null} the picker of the map dialog now open */
    function mapBox() {
        return mapSlot ? /** @type {HTMLElement|null} */ (mapSlot.querySelector('[data-point-picker]')) : null;
    }

    /**
     * A fresh picker at every opening — the core wires each box once —
     * holding the event form's current choice, and looking up the location
     * text as it stands in the form, saved or not.
     *
     * @returns {void}
     */
    function fillMap() {
        if (!mapSlot || !mapTemplate || !mapLocation) return;
        // A fresh field at every opening: the previous picker listened on
        // the old one, and would otherwise outlive its map (and keep it).
        var freshLocation = /** @type {HTMLInputElement} */ (mapLocation.cloneNode(false));
        mapLocation.replaceWith(freshLocation);
        mapLocation = freshLocation;
        mapLocation.value = locationInput.value.trim();
        if (mapLocationText) {
            mapLocationText.textContent = mapLocation.value || '(vide : placez le point à la main)';
        }
        if (mapStatus) {
            mapStatus.textContent = '';
            mapStatus.classList.add('d-none');
        }
        mapSlot.replaceChildren(mapTemplate.content.cloneNode(true));
        var box = mapBox();
        if (!box) return;
        box.dataset.manual = point.manual;
        /** @type {Array<[string, string]>} */ ([
            ['[data-point-picker-latitude]', point.latitude],
            ['[data-point-picker-longitude]', point.longitude],
            ['[data-point-picker-automatic]', point.automatic],
            ['[data-point-picker-address]', point.address],
            ['[data-point-picker-manual]', point.manual],
            ['[data-point-picker-reset]', point.reset]
        ]).forEach(function (pair) {
            var input = field(box, pair[0]);
            if (input) input.value = pair[1];
        });
    }

    /** @returns {void} */
    function wireMap() {
        var handle = window.ScoutMagicPointPicker ? window.ScoutMagicPointPicker.wire(mapBox()) : null;
        if (handle) handle.refresh();
    }

    /**
     * « Utiliser ce point »: the picker's state becomes the event form's.
     *
     * @returns {void}
     */
    function confirmMap() {
        var box = mapBox();
        if (box) {
            point = {
                latitude: (field(box, '[data-point-picker-latitude]')?.value || '').trim(),
                longitude: (field(box, '[data-point-picker-longitude]')?.value || '').trim(),
                automatic: field(box, '[data-point-picker-automatic]')?.value || '0',
                address: field(box, '[data-point-picker-address]')?.value || '',
                manual: field(box, '[data-point-picker-manual]')?.value || '0',
                reset: field(box, '[data-point-picker-reset]')?.value || '0'
            };
            describePoint();
        }
        closeMap();
    }

    /**
     * The event dialog gives way to the map's — Bootstrap does not stack
     * modals — and comes back when the map closes, its fields untouched.
     *
     * @returns {void}
     */
    function openMap() {
        if (!mapModalEl) return;
        fillMap();
        if (modal && mapModal) {
            eventModalEl.addEventListener('hidden.bs.modal', function () {
                mapModal.show();
            }, { once: true });
            modal.hide();
        } else {
            eventModalEl.classList.remove('show');
            mapModalEl.classList.add('show');
            wireMap();
        }
    }

    /** @returns {void} */
    function closeMap() {
        if (mapModal) {
            mapModal.hide();
        } else if (mapModalEl) {
            mapModalEl.classList.remove('show');
            mapClosed();
        }
    }

    /** @returns {void} */
    function mapClosed() {
        if (mapSlot) mapSlot.replaceChildren();
        showModal();
    }

    if (mapButton && mapModalEl) {
        mapButton.addEventListener('click', openMap);
        mapModalEl.addEventListener('shown.bs.modal', wireMap);
        // Confirmed or cancelled, the event dialog comes back.
        mapModalEl.addEventListener('hidden.bs.modal', mapClosed);
        if (mapConfirm) mapConfirm.addEventListener('click', confirmMap);
    }
    locationInput.addEventListener('input', describePoint);

    function showModal() {
        // Without the Bootstrap bundle (a stripped page, or jsdom) the
        // dialog is shown by hand rather than not at all.
        if (modal) {
            modal.show();
        } else {
            eventModalEl.classList.add('show');
        }
    }

    /**
     * The message to show for a failed call: the server's own French error
     * when it answered JSON, a generic line when it did not.
     *
     * @param {{ok: boolean, status: number, data: any}} res
     * @returns {string}
     */
    function failureMessage(res) {
        return res.data?.error || 'Erreur : réponse serveur invalide.';
    }

    /**
     * Shows a failure inside the dialog, next to the form it is about.
     * textContent, never innerHTML: the message comes from the server.
     *
     * @param {{ok: boolean, status: number, data: any}} res
     * @returns {void}
     */
    function showError(res) {
        errorBox.textContent = failureMessage(res);
        errorBox.classList.remove('d-none');
    }

    /**
     * Opens the dialog on a blank event pre-filled with the unit's defaults.
     *
     * @param {string} dateStr The clicked day, YYYY-MM-DD.
     * @returns {void}
     */
    function openAddModal(dateStr) {
        idInput.value = '';
        // Another opening is another event, even an identical one.
        creationToken = null;
        submitBtn.disabled = false;
        titleInput.value = defaultTitle;
        if (defaultCalendarId !== null) {
            calendarSelect.value = String(defaultCalendarId);
        }
        startDateInput.value = dateStr;
        endDateInput.value = dateStr;
        startTimeInput.value = defaultStartTime;
        endTimeInput.value = defaultEndTime;
        locationInput.value = defaultLocation;
        descriptionInput.value = '';
        point = noPoint();
        describePoint();
        modalTitle.textContent = 'Ajouter un évènement';
        submitBtn.textContent = 'Ajouter';
        deleteBtn.classList.add('d-none');
        errorBox.classList.add('d-none');
        if (retroAutoCreateWrap) {
            retroAutoCreateWrap.classList.remove('d-none');
            retroAutoCreateInput.checked = false;
        }
        if (retroLinkWrap) retroLinkWrap.classList.add('d-none');
        showModal();
    }

    /**
     * Opens the dialog on an existing event, read from the clicked bar's
     * data-* attributes (partials/month_grid.html.twig renders them).
     *
     * @param {DOMStringMap} dataset
     * @returns {void}
     */
    function openEditModal(dataset) {
        idInput.value = dataset.id;
        calendarSelect.value = dataset.calendarId;
        titleInput.value = dataset.title;
        startDateInput.value = dataset.startDate;
        endDateInput.value = dataset.endDate || '';
        startTimeInput.value = dataset.startTime || '';
        endTimeInput.value = dataset.endTime || '';
        locationInput.value = dataset.location;
        descriptionInput.value = dataset.description;
        point = savedPoint(dataset);
        describePoint();
        modalTitle.textContent = "Modifier l'évènement";
        submitBtn.textContent = 'Enregistrer';
        submitBtn.disabled = false;
        deleteBtn.classList.remove('d-none');
        errorBox.classList.add('d-none');
        if (retroAutoCreateWrap) {
            var hasLinkedRetro = dataset.hasLinkedRetro === '1';
            retroAutoCreateWrap.classList.toggle('d-none', hasLinkedRetro);
            retroAutoCreateInput.checked = dataset.autoCreateRetro === '1';
        }
        if (retroLinkWrap) {
            if (dataset.retroLink) {
                // Populate before revealing: the wrap and the anchor inside it
                // share no other content, so removing d-none before the href/
                // text are set would briefly expose an empty, non-navigable
                // link — every other populate+reveal pair in this codebase
                // (e.g. modules/sos_staff/views/config.html.twig's
                // consumer-key-validation-link) follows this same order.
                retroLinkAnchor.href = dataset.retroLink;
                retroLinkAnchor.textContent = dataset.retroLinkTitle || dataset.retroLink;
                retroLinkWrap.classList.remove('d-none');
            } else {
                retroLinkWrap.classList.add('d-none');
            }
        }
        showModal();
    }

    // Both are real <button> elements (partials/month_grid.html.twig renders them
    // as buttons whenever the caller marks them clickable), so Enter and Space
    // already fire a click — no keyboard handler of our own, and none of the
    // inline onKeyDown attribute this site's CSP would refuse to run anyway.
    /** @type {NodeListOf<HTMLElement>} */ (document.querySelectorAll('.calendar-day-cell--clickable')).forEach(function (cell) {
        cell.addEventListener('click', function () {
            // Nowhere to file it: an animateur with no section of their own.
            // The page says so in its own words; opening an empty dialog on
            // top of that would only be a second, worse way of saying it.
            if (!editableCalendarIds.length) return;
            openAddModal(cell.dataset.date);
        });
    });

    /** @type {NodeListOf<HTMLElement>} */ (document.querySelectorAll('.calendar-event-bar--clickable')).forEach(function (bar) {
        bar.addEventListener('click', function (e) {
            // The bar sits on top of the day cell in the same grid, so without
            // this a click on a bar would also open the "add an event" modal.
            e.stopPropagation();
            // Another section's event: the dialog's calendar list does not
            // contain its calendar, so opening it would silently offer to
            // MOVE the event into one of ours — and the server would refuse
            // on submit. Do nothing instead.
            if (!isEditableCalendar(bar.dataset.calendarId)) return;
            openEditModal(bar.dataset);
        });
    });

    /**
     * The single-use token of a new event (Core\Creation\CreationGuard):
     * the same for every send of the same content — a second tap, a retry
     * after a lost connection — so the server adds one event; another as
     * soon as anything was changed. A browser without crypto.randomUUID()
     * sends none, and the event is added as before.
     *
     * @param {string} content
     * @returns {string|null}
     */
    function creationTokenFor(content) {
        if (typeof crypto === 'undefined' || typeof crypto.randomUUID !== 'function') {
            return null;
        }
        if (creationToken === null || creationToken.content !== content) {
            creationToken = { content: content, token: crypto.randomUUID() };
        }
        return creationToken.token;
    }

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        // A second submit while the first is on its way (Enter in a field).
        if (submitBtn.disabled) return;
        var isUpdate = idInput.value !== '';
        var payload = /** @type {Object.<string, any>} */ ({
            calendar_id: Number.parseInt(calendarSelect.value, 10),
            title: titleInput.value,
            start_date: startDateInput.value,
            end_date: endDateInput.value,
            start_time: startTimeInput.value,
            end_time: endTimeInput.value,
            location: locationInput.value,
            description: descriptionInput.value,
            latitude: point.latitude,
            longitude: point.longitude,
            point_automatic: point.automatic,
            point_address: point.address,
            point_manual: point.manual,
            point_reset: point.reset
        });
        if (retroAutoCreateWrap && !retroAutoCreateWrap.classList.contains('d-none')) {
            payload.auto_create_retro = retroAutoCreateInput.checked;
        }
        if (isUpdate) {
            payload.event_id = Number.parseInt(idInput.value, 10);
        } else {
            payload.creation_token = creationTokenFor(JSON.stringify(payload));
        }

        var idleLabel = submitBtn.textContent;
        submitBtn.textContent = isUpdate ? 'Enregistrement en cours…' : 'Ajout en cours…';
        var res = await api.withDisabled(submitBtn, function () {
            return api.postJson(isUpdate ? '/chefs/calendar/event-update' : '/chefs/calendar/event-create', payload);
        });
        if (res.data?.success) {
            // Held until the page is replaced: the reload takes a moment too.
            submitBtn.disabled = true;
            window.location.reload();
        } else {
            submitBtn.textContent = idleLabel;
            showError(res);
        }
    });

    deleteBtn.addEventListener('click', async function () {
        var confirmed = await window.ScoutMagicConfirm.ask({
            message: 'Supprimer cet évènement ?',
            confirmLabel: 'Supprimer'
        });
        if (!confirmed) return;

        var res = await api.withDisabled(deleteBtn, function () {
            return api.postJson('/chefs/calendar/event-delete', {
                event_id: Number.parseInt(idInput.value, 10)
            });
        });
        if (res.data?.success) {
            window.location.reload();
        } else {
            showError(res);
        }
    });
})();
