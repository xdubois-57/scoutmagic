// Isolated JavaScript unit test — jsdom DOM only, no network. The event
// dialog's map (#1894): the choice lives in the event form until the event
// is saved, the map opens on the location text as typed, confirming copies
// the picker's state into the form, cancelling keeps the previous choice.
//
// Exercises the REAL public/assets/js/calendar-chief.js. Leaflet is absent,
// so the core picker (point-picker.js) is not loaded: the map dialog's
// picker box is plain fields here, which is what calendar-chief.js reads
// and writes — what the map does with them is point-picker.test.js's.
// Without the Bootstrap bundle the script swaps the dialogs by hand; the
// « Annuler » of a real page is Bootstrap's own `hidden.bs.modal`, fired
// below the way Bootstrap fires it.
import { beforeEach, describe, expect, it, vi } from 'vitest';

function jsonResponse(data) {
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(data) });
}

async function settle() {
    await new Promise((resolve) => setTimeout(resolve, 0));
}

/** @param {Record<string, string>} point the bar's point attributes */
function buildDom(point) {
    const attributes = Object.entries({
        id: '42',
        'calendar-id': '3',
        title: 'Sortie',
        'start-date': '2026-07-01',
        location: 'Les Marnières (Ohain)',
        description: '',
        ...point,
    }).map(([key, value]) => `data-${key}="${value}"`).join(' ');
    document.head.innerHTML = '<meta name="csrf-token" content="tok">';
    document.body.innerHTML = `
        <button type="button" class="calendar-day-cell calendar-day-cell--clickable" data-date="2026-07-15"></button>
        <button type="button" class="calendar-event-bar calendar-event-bar--clickable" ${attributes}>Sortie</button>
        <div class="modal" id="eventModal">
            <h2 id="eventModal-title"></h2>
            <form id="event-form">
                <input type="hidden" id="event-id" value="">
                <input type="text" id="event-title">
                <select id="event-calendar"><option value="3">Éclaireurs</option></select>
                <input type="date" id="event-start-date">
                <input type="date" id="event-end-date">
                <input type="time" id="event-start-time">
                <input type="time" id="event-end-time">
                <input type="text" id="event-location">
                <button type="button" id="event-location-map">carte</button>
                <p id="event-point-status"></p>
                <textarea id="event-description"></textarea>
                <div class="d-none" id="event-form-error"></div>
            </form>
            <button type="button" class="d-none" id="event-form-delete"></button>
            <button type="submit" form="event-form" id="event-form-submit"></button>
        </div>
        <div class="modal" id="eventMapModal">
            <strong id="event-map-location-text"></strong>
            <input type="hidden" id="event-map-location" value="">
            <p class="d-none" id="event-map-status"></p>
            <div id="event-map-slot"></div>
            <template id="event-map-template">
                <fieldset data-point-picker data-manual="0">
                    <input type="hidden" value="0" data-point-picker-automatic>
                    <input type="hidden" value="" data-point-picker-address>
                    <input type="hidden" value="0" data-point-picker-manual>
                    <input type="hidden" value="0" data-point-picker-reset>
                    <input type="text" value="" data-point-picker-latitude>
                    <input type="text" value="" data-point-picker-longitude>
                </fieldset>
            </template>
            <button type="button" id="event-map-confirm">Utiliser ce point</button>
        </div>
        <script type="application/json" id="calendar-chief-data">${JSON.stringify({
            defaultTitle: 'Réunion',
            defaultLocation: 'Local',
            editableCalendarIds: [3],
            defaultCalendarId: 3,
        })}</script>
    `;
}

async function boot(point = {}) {
    buildDom(point);
    vi.resetModules();
    await import('../../public/assets/js/api.js');
    await import('../../public/assets/js/calendar-chief.js');
}

/** @returns {any} */
function el(id) {
    return document.getElementById(id);
}

function box() {
    return el('event-map-slot').querySelector('[data-point-picker]');
}

/** @param {string} selector @returns {any} */
function boxField(selector) {
    return box().querySelector(selector);
}

function openEdit() {
    document.querySelector('.calendar-event-bar--clickable').dispatchEvent(new Event('click', { bubbles: true }));
}

function openAdd() {
    document.querySelector('.calendar-day-cell--clickable').dispatchEvent(new Event('click', { bubbles: true }));
}

async function submitted() {
    el('event-form').dispatchEvent(new Event('submit'));
    await settle();
    return JSON.parse(fetch.mock.calls[0][1].body);
}

beforeEach(() => {
    vi.restoreAllMocks();
    global.fetch = vi.fn(() => jsonResponse({ success: true }));
    delete window.bootstrap;
    delete window.ScoutMagicPointPicker;
    Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
});

describe('calendar-chief.js: the location point', () => {
    it('reopens an event on its saved point, a human\'s, and posts it back untouched', async () => {
        await boot({ latitude: '50.704128', longitude: '4.452134', 'point-manual': '1' });
        openEdit();

        expect(el('event-point-status').textContent).toBe('Point placé sur la carte (50.704128, 4.452134).');
        const body = await submitted();
        expect(body).toMatchObject({
            latitude: '50.704128', longitude: '4.452134',
            point_automatic: '0', point_manual: '1', point_reset: '0',
        });
    });

    it('opens the map on the location as typed, unsaved, with the form\'s current choice', async () => {
        await boot({ latitude: '50.704128', longitude: '4.452134', 'point-manual': '0' });
        openEdit();
        el('event-location').value = '  Domaine de Mozet ';

        el('event-location-map').click();

        expect(el('event-map-location').value).toBe('Domaine de Mozet');
        expect(el('event-map-location-text').textContent).toBe('Domaine de Mozet');
        expect(el('eventModal').classList.contains('show')).toBe(false);
        expect(el('eventMapModal').classList.contains('show')).toBe(true);
        expect(boxField('[data-point-picker-latitude]').value).toBe('50.704128');
        expect(boxField('[data-point-picker-automatic]').value).toBe('1');
        // The pin was found for the SAVED text: the picker compares.
        expect(boxField('[data-point-picker-address]').value).toBe('Les Marnières (Ohain)');
    });

    it('gives every opening a fresh location field, so a closed picker keeps no listener', async () => {
        await boot();
        openEdit();
        el('event-location-map').click();
        const first = el('event-map-location');
        el('eventMapModal').dispatchEvent(new Event('hidden.bs.modal'));
        el('event-location-map').click();

        expect(el('event-map-location')).not.toBe(first);
        expect(first.isConnected).toBe(false);
    });

    it('lets a point be placed by hand when the location is empty', async () => {
        await boot();
        openAdd();
        el('event-location').value = '';
        el('event-location-map').click();

        expect(el('event-map-location-text').textContent).toContain('placez le point à la main');
        boxField('[data-point-picker-latitude]').value = '50.5';
        boxField('[data-point-picker-longitude]').value = '4.25';
        boxField('[data-point-picker-manual]').value = '1';
        el('event-map-confirm').click();

        expect(el('eventMapModal').classList.contains('show')).toBe(false);
        expect(el('eventModal').classList.contains('show')).toBe(true);
        expect(el('event-map-slot').children).toHaveLength(0);
        expect(el('event-point-status').textContent).toBe('Point placé sur la carte (50.5, 4.25).');
        expect(await submitted()).toMatchObject({ latitude: '50.5', longitude: '4.25', point_manual: '1' });
    });

    it('keeps the previous choice when the map is cancelled', async () => {
        await boot({ latitude: '50.704128', longitude: '4.452134', 'point-manual': '1' });
        openEdit();
        el('event-location-map').click();
        boxField('[data-point-picker-latitude]').value = '10';
        // « Annuler »: Bootstrap hides the dialog and says so.
        el('eventMapModal').dispatchEvent(new Event('hidden.bs.modal'));

        expect(el('event-map-slot').children).toHaveLength(0);
        expect((await submitted()).latitude).toBe('50.704128');
    });

    it('carries « Réinitialiser » over to the event form', async () => {
        await boot({ latitude: '50.704128', longitude: '4.452134', 'point-manual': '1' });
        openEdit();
        el('event-location-map').click();
        boxField('[data-point-picker-latitude]').value = '';
        boxField('[data-point-picker-longitude]').value = '';
        boxField('[data-point-picker-manual]').value = '0';
        boxField('[data-point-picker-reset]').value = '1';
        el('event-map-confirm').click();

        expect(el('event-point-status').textContent).toBe('Aucun point sur la carte.');
        expect(await submitted()).toMatchObject({ latitude: '', longitude: '', point_manual: '0', point_reset: '1' });
    });

    it('says when an automatic point belongs to the text as it was', async () => {
        await boot({ latitude: '50.704128', longitude: '4.452134', 'point-manual': '0' });
        openEdit();
        expect(el('event-point-status').textContent).toBe('Point trouvé depuis la localisation (50.704128, 4.452134).');

        el('event-location').value = 'Local';
        el('event-location').dispatchEvent(new Event('input'));

        expect(el('event-point-status').textContent).toContain('il ne sera pas gardé');
        // Spelling alone is not another place.
        el('event-location').value = '  les marnieres (ohain) ';
        el('event-location').dispatchEvent(new Event('input'));
        expect(el('event-point-status').textContent).toContain('Point trouvé');
    });

    it('starts every new event without a point, whatever the last one had', async () => {
        await boot({ latitude: '50.704128', longitude: '4.452134', 'point-manual': '1' });
        openEdit();
        openAdd();

        expect(el('event-point-status').textContent).toBe('Aucun point sur la carte.');
        expect(await submitted()).toMatchObject({ latitude: '', point_manual: '0' });
    });

    it('wires the fresh picker of each opening through the core', async () => {
        const refresh = vi.fn();
        await boot();
        window.ScoutMagicPointPicker = { wire: vi.fn(() => ({ locate: vi.fn(), refresh })) };
        openAdd();
        el('event-location-map').click();

        expect(window.ScoutMagicPointPicker.wire).toHaveBeenCalledWith(box());
        expect(refresh).toHaveBeenCalled();
    });
});
