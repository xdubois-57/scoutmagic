// Isolated JavaScript unit test — jsdom only, no network. Exercises the
// REAL public/assets/js/covoiturage-organize.js (imported below, never
// reimplemented): the carpool organiser's form — the place of the chosen
// events, and how it hands the address to the core's point picker. The
// picker itself is tested on its own (tests/js/point-picker.test.js).
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

function buildForm({ lat = '', lng = '', manual = '0', address = '', locate = false, pointAddress = '', outbound = '', back = '', divergingIds = '' } = {}) {
    const locateUrl = locate ? 'data-locate-url="/covoiturage/organiser/adresse"' : '';
    document.body.innerHTML = `
        <div id="carpool-events"></div>
        <input id="carpool-address" value="${address}">
        <p class="d-none" id="carpool-address-status"></p>
        <input type="date" id="carpool-outbound" value="${outbound}">
        <input type="date" id="carpool-return" value="${back}">
        <div class="d-none" id="carpool-location-warning">
            <div class="d-none" data-carpool-mismatch>
                Lieux<span data-carpool-locations></span>
                <input type="checkbox" name="confirm_locations" value="1">
            </div>
            <div class="d-none" data-carpool-divergence>
                <input type="hidden" name="sync_event_ids" value="${divergingIds}" data-carpool-sync-ids>
                Diffère de <span data-carpool-divergent-events data-ids="${divergingIds}"></span>
                <input type="checkbox" name="sync_event_locations" value="1" id="carpool-sync-events">
                <span data-carpool-sync-consequence>Conséquence.</span>
                <span class="d-none" data-carpool-sync-no-point>Point retiré.</span>
                <span class="d-none" data-carpool-sync-blocked></span>
            </div>
        </div>
        <fieldset data-point-picker data-manual="${manual}" ${locateUrl}
                  data-address-field="carpool-address" data-address-status="carpool-address-status">
            <input type="hidden" name="point_automatic" value="0" data-point-picker-automatic>
            <input type="hidden" name="point_manual" value="${manual}" data-point-picker-manual>
            <input type="hidden" name="point_address" value="${pointAddress}" data-point-picker-address>
            <input type="hidden" name="point_reset" value="0" data-point-picker-reset>
            <div data-point-picker-fields>
                <input id="carpool-latitude" name="latitude" value="${lat}" data-point-picker-latitude>
                <input id="carpool-longitude" name="longitude" value="${lng}" data-point-picker-longitude>
            </div>
            <div class="d-none" data-point-picker-map-box>
                <div data-point-picker-map></div>
                <span class="d-none" data-point-picker-origin></span>
                <span class="d-none" data-point-picker-empty>Aucun point défini.</span>
                <button type="button" data-point-picker-reset-button>Réinitialiser</button>
            </div>
        </fieldset>
    `;
}

function stubLeaflet() {
    const state = { markers: [], clickHandler: null, views: [], bounds: [], maps: 0 };
    const map = {
        setView: (center, zoom) => { state.views.push({ center, zoom }); return map; },
        fitBounds: (bounds) => { state.bounds.push(bounds); return map; },
        on: (event, handler) => { if (event === 'click') state.clickHandler = handler; return map; },
        invalidateSize: () => map,
    };
    window.L = {
        map: () => { state.maps++; return map; },
        tileLayer: () => ({ addTo: () => {} }),
        divIcon: (options) => ({ divIcon: options }),
        marker: (position, options = {}) => {
            let current = position;
            const handlers = {};
            const marker = {
                options,
                addTo: () => marker,
                on: (event, handler) => { handlers[event] = handler; return marker; },
                getLatLng: () => ({ lat: current[0], lng: current[1] }),
                setLatLng: (p) => { current = p; return marker; },
                remove: () => { marker.removed = true; return marker; },
                drag: (p) => { current = p; handlers.dragend(); },
            };
            state.markers.push(marker);
            return marker;
        },
    };
    return state;
}

async function load() {
    vi.resetModules();
    await import('../../public/assets/js/api.js');
    await import('../../public/assets/js/map.js');
    await import('../../public/assets/js/point-picker.js');
    await import('../../public/assets/js/covoiturage-organize.js');
}

const value = (id) => /** @type {HTMLInputElement} */ (document.getElementById(id)).value;

describe('covoiturage-organize', () => {
    beforeEach(() => {
        delete window.L;
        delete window.ScoutMagicMap;
        delete window.ScoutMagicPointPicker;
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    describe('the place of the chosen events', () => {
        async function choose(locations, ids = [1, 2]) {
            window.ScoutMagicApi.getJson = vi.fn().mockResolvedValue({ ok: true, status: 200, data: { success: true, locations } });
            document.getElementById('carpool-events').dispatchEvent(new CustomEvent('search-picker:change', {
                detail: { selected: ids.map((id) => ({ id, label: 'E' + id })) },
            }));
            await vi.waitFor(() => expect(window.ScoutMagicApi.getJson).toHaveBeenCalled());
            await Promise.resolve();
        }

        beforeEach(async () => {
            buildForm();
            await load();
        });

        it('asks for the places of the retained events and fills an empty address', async () => {
            await choose(['Plaine de Basse-Wavre']);

            expect(window.ScoutMagicApi.getJson).toHaveBeenCalledWith(
                '/covoiturage/organiser/lieux?ids=1%2C2&address=&latitude=&longitude='
            );
            expect(value('carpool-address')).toBe('Plaine de Basse-Wavre');
            expect(document.getElementById('carpool-location-warning').classList.contains('d-none')).toBe(true);
        });

        it('never overwrites an address the chief typed', async () => {
            /** @type {HTMLInputElement} */ (document.getElementById('carpool-address')).value = 'Entrée nord';
            await choose(['Plaine de Basse-Wavre']);

            expect(value('carpool-address')).toBe('Entrée nord');
        });

        // Issue #692: the events' dates fill the date fields still empty —
        // the earliest start and the latest end — never over a typed one.
        async function chooseWithDates(dates) {
            window.ScoutMagicApi.getJson = vi.fn().mockResolvedValue({
                ok: true, status: 200, data: { success: true, locations: [], dates },
            });
            document.getElementById('carpool-events').dispatchEvent(new CustomEvent('search-picker:change', {
                detail: { selected: [{ id: 1, label: 'E1' }, { id: 2, label: 'E2' }] },
            }));
            await vi.waitFor(() => expect(window.ScoutMagicApi.getJson).toHaveBeenCalled());
            await Promise.resolve();
        }

        it('fills the empty dates with the events\' earliest start and latest end', async () => {
            await chooseWithDates({ outbound: '2026-10-10', return: '2026-10-12' });

            expect(value('carpool-outbound')).toBe('2026-10-10');
            expect(value('carpool-return')).toBe('2026-10-12');
        });

        it('never overwrites a date the chief typed', async () => {
            buildForm({ outbound: '2026-10-09' });
            await load();

            await chooseWithDates({ outbound: '2026-10-10', return: '2026-10-12' });

            expect(value('carpool-outbound')).toBe('2026-10-09');
            expect(value('carpool-return')).toBe('2026-10-12');
        });

        it('leaves the return empty for a one-day outing', async () => {
            await chooseWithDates({ outbound: '2026-10-10', return: null });

            expect(value('carpool-outbound')).toBe('2026-10-10');
            expect(value('carpool-return')).toBe('');
        });

        it('ignores an answer without dates, or with a date that is not one', async () => {
            await chooseWithDates(null);
            expect(value('carpool-outbound')).toBe('');

            await chooseWithDates({ outbound: '10/10/2026', return: '' });
            expect(value('carpool-outbound')).toBe('');
            expect(value('carpool-return')).toBe('');
        });

        it('warns when the events disagree about the place', async () => {
            await choose(['Plaine de Basse-Wavre', 'Gîte de Han']);

            const warning = document.getElementById('carpool-location-warning');
            expect(warning.classList.contains('d-none')).toBe(false);
            expect(warning.textContent).toContain('Plaine de Basse-Wavre ; Gîte de Han');
        });
    });

    describe('the point on the map (the core\'s point picker, #1353)', () => {
        const FOUND = { success: true, found: true, latitude: 50.125, longitude: 5.187 };

        it('leaves the two coordinate fields alone when Leaflet is not there', async () => {
            buildForm({ lat: '50.72', lng: '4.64' });
            await load();

            expect(document.querySelector('[data-point-picker-fields]').classList.contains('d-none')).toBe(false);
        });

        it('turns the carpool\'s fields into the core\'s map', async () => {
            const leaflet = stubLeaflet();
            buildForm({ lat: '50.718400', lng: '4.635900' });
            await load();

            expect(document.querySelector('[data-point-picker-fields]').classList.contains('d-none')).toBe(false);
            expect(document.querySelector('[data-point-picker-map-box]').classList.contains('d-none')).toBe(false);
            leaflet.markers[0].drag([50.7201, 4.6412]);
            expect(value('carpool-latitude')).toBe('50.720100');
            expect(document.querySelector('[data-point-picker-origin]').textContent).toBe('Placé à la main');
        });

        it('looks the address up through the carpool\'s route when the events fill it', async () => {
            stubLeaflet();
            buildForm({ locate: true });
            await load();
            window.ScoutMagicApi.getJson = vi.fn()
                .mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, locations: ['Plaine de Basse-Wavre'] } })
                .mockResolvedValue({ ok: true, status: 200, data: FOUND });
            document.getElementById('carpool-events').dispatchEvent(new CustomEvent('search-picker:change', {
                detail: { selected: [{ id: 1, label: 'E1' }] },
            }));
            await vi.waitFor(() => expect(window.ScoutMagicApi.getJson).toHaveBeenCalledWith(
                '/covoiturage/organiser/adresse?q=Plaine%20de%20Basse-Wavre'
            ));
        });

        it('fills the address from the events without a map, and asks for nothing more', async () => {
            buildForm({ locate: true });
            await load();
            window.ScoutMagicApi.getJson = vi.fn()
                .mockResolvedValue({ ok: true, status: 200, data: { success: true, locations: ['Plaine de Basse-Wavre'] } });
            document.getElementById('carpool-events').dispatchEvent(new CustomEvent('search-picker:change', {
                detail: { selected: [{ id: 1, label: 'E1' }] },
            }));
            await vi.waitFor(() => expect(value('carpool-address')).toBe('Plaine de Basse-Wavre'));
            await vi.waitFor(() => expect(window.ScoutMagicApi.getJson).toHaveBeenCalledTimes(2));

            // Only the place, asked again for the address just filled
            // (#1894): never the map service, which has no map to serve.
            const urls = window.ScoutMagicApi.getJson.mock.calls.map((call) => call[0]);
            expect(urls.every((url) => url.startsWith('/covoiturage/organiser/lieux?'))).toBe(true);
        });
    });

    describe('the carpool\'s place against its events\' (#1894)', () => {
        const DIVERGING = {
            success: true,
            locations: ['Local'],
            diverging: [{ id: 1, title: 'Fête', location: 'Local' }],
            blocked: [],
            blocked_message: '',
            points: [],
        };

        async function answer(data, trigger) {
            window.ScoutMagicApi.getJson = vi.fn().mockResolvedValue({ ok: true, status: 200, data });
            trigger();
            await vi.waitFor(() => expect(window.ScoutMagicApi.getJson).toHaveBeenCalled());
            await Promise.resolve();
            await Promise.resolve();
        }

        function chooseOne() {
            document.getElementById('carpool-events').dispatchEvent(new CustomEvent('search-picker:change', {
                detail: { selected: [{ id: 1, label: 'Fête' }] },
            }));
        }

        const zone = () => document.getElementById('carpool-location-warning');
        const divergence = () => document.querySelector('[data-carpool-divergence]');
        const sync = () => /** @type {HTMLInputElement} */ (document.getElementById('carpool-sync-events'));

        it('warns even for a single event whose place is another, with the box unchecked', async () => {
            buildForm({ address: 'Les Marnières (Ohain)' });
            await load();

            await answer(DIVERGING, chooseOne);

            expect(zone().classList.contains('d-none')).toBe(false);
            expect(document.querySelector('[data-carpool-mismatch]').classList.contains('d-none')).toBe(true);
            expect(divergence().classList.contains('d-none')).toBe(false);
            expect(divergence().textContent).toContain('« Fête » (Local)');
            expect(sync().checked).toBe(false);
            // No point on the carpool: the events' will be removed, and the page says so.
            expect(document.querySelector('[data-carpool-sync-no-point]').classList.contains('d-none')).toBe(false);
        });

        it('posts the events it lists, so the save can refuse a list that moved', async () => {
            buildForm({ address: 'Les Marnières (Ohain)' });
            await load();

            await answer({ ...DIVERGING, diverging: [{ id: 4, title: 'Fête', location: 'Local' }, { id: 9, title: 'Camp', location: '' }] }, chooseOne);

            expect(document.querySelector('[data-carpool-sync-ids]').value).toBe('4,9');
        });

        it('keeps the « point retiré » sentence hidden when the save adopts an event\'s point', async () => {
            buildForm({ address: 'Les Marnières (Ohain)' });
            await load();

            await answer({ ...DIVERGING, has_point: true }, chooseOne);

            expect(divergence().classList.contains('d-none')).toBe(false);
            expect(document.querySelector('[data-carpool-sync-no-point]').classList.contains('d-none')).toBe(true);
        });

        it('names an event without a location', async () => {
            buildForm({ address: 'Les Marnières (Ohain)' });
            await load();

            await answer({ ...DIVERGING, locations: [], diverging: [{ id: 1, title: 'Fête', location: '' }] }, chooseOne);

            expect(divergence().textContent).toContain('« Fête » (sans localisation)');
        });

        it('asks again with the address and point as they stand when the address changes', async () => {
            vi.useFakeTimers();
            try {
                buildForm({ address: 'Local', lat: '50.7', lng: '4.45' });
                await load();
                window.ScoutMagicApi.getJson = vi.fn().mockResolvedValue({ ok: true, status: 200, data: DIVERGING });
                chooseOne();
                await vi.runAllTimersAsync();
                window.ScoutMagicApi.getJson.mockClear();

                const address = /** @type {HTMLInputElement} */ (document.getElementById('carpool-address'));
                address.value = 'Les Marnières (Ohain)';
                address.dispatchEvent(new Event('change'));
                await vi.runAllTimersAsync();

                expect(window.ScoutMagicApi.getJson).toHaveBeenCalledWith(
                    '/covoiturage/organiser/lieux?ids=1&address=Les%20Marni%C3%A8res%20(Ohain)&latitude=50.7&longitude=4.45'
                );
            } finally {
                vi.useRealTimers();
            }
        });

        it('unchecks the box when the destination changes, and keeps it otherwise', async () => {
            vi.useFakeTimers();
            try {
                buildForm({ address: 'Les Marnières (Ohain)', divergingIds: '1' });
                // The page opened on a saved carpool linked to event 1.
                document.getElementById('carpool-events').dataset.selected = JSON.stringify([{ id: 1, label: 'Fête' }]);
                await load();
                window.ScoutMagicApi.getJson = vi.fn().mockResolvedValue({ ok: true, status: 200, data: DIVERGING });
                sync().checked = true;

                // The same events, the same destination: the choice stays.
                document.dispatchEvent(new CustomEvent('point-picker:change'));
                await vi.runAllTimersAsync();
                expect(sync().checked).toBe(true);

                const address = /** @type {HTMLInputElement} */ (document.getElementById('carpool-address'));
                address.value = 'Gîte de Han';
                address.dispatchEvent(new Event('change'));
                await vi.runAllTimersAsync();
                expect(sync().checked).toBe(false);
            } finally {
                vi.useRealTimers();
            }
        });

        it('unchecks the box when the pin moves, the events and the address unchanged', async () => {
            vi.useFakeTimers();
            try {
                buildForm({ address: 'Les Marnières (Ohain)', divergingIds: '1', lat: '50.7', lng: '4.45' });
                document.getElementById('carpool-events').dataset.selected = JSON.stringify([{ id: 1, label: 'Fête' }]);
                await load();
                window.ScoutMagicApi.getJson = vi.fn().mockResolvedValue({ ok: true, status: 200, data: DIVERGING });
                sync().checked = true;

                const latitude = /** @type {HTMLInputElement} */ (document.querySelector('[data-point-picker-latitude]'));
                latitude.value = '50.9';
                document.dispatchEvent(new CustomEvent('point-picker:change'));
                await vi.runAllTimersAsync();

                expect(sync().checked).toBe(false);
            } finally {
                vi.useRealTimers();
            }
        });

        it('unchecks the box at once when the pin moves, before the server answers', async () => {
            vi.useFakeTimers();
            try {
                buildForm({ address: 'Les Marnières (Ohain)', divergingIds: '1', lat: '50.7', lng: '4.45' });
                document.getElementById('carpool-events').dataset.selected = JSON.stringify([{ id: 1, label: 'Fête' }]);
                await load();
                window.ScoutMagicApi.getJson = vi.fn(() => new Promise(() => {}));
                sync().checked = true;

                const latitude = /** @type {HTMLInputElement} */ (document.querySelector('[data-point-picker-latitude]'));
                latitude.value = '50.9';
                document.dispatchEvent(new CustomEvent('point-picker:change'));

                // A save sent now, the timer and the answer still pending.
                expect(sync().checked).toBe(false);
                expect(window.ScoutMagicApi.getJson).not.toHaveBeenCalled();
            } finally {
                vi.useRealTimers();
            }
        });

        it('unchecks the box at once when an event joins the selection, even one that agrees', async () => {
            buildForm({ address: 'Les Marnières (Ohain)', divergingIds: '1' });
            document.getElementById('carpool-events').dataset.selected = JSON.stringify([{ id: 1, label: 'Fête' }]);
            await load();
            window.ScoutMagicApi.getJson = vi.fn(() => new Promise(() => {}));
            sync().checked = true;

            document.getElementById('carpool-events').dispatchEvent(new CustomEvent('search-picker:change', {
                detail: { selected: [{ id: 1, label: 'Fête' }, { id: 2, label: 'Camp' }] },
            }));

            expect(sync().checked).toBe(false);
        });

        it('still fills the address from the events when a point change overtakes their answer', async () => {
            vi.useFakeTimers();
            try {
                buildForm({ address: '' });
                await load();
                /** @type {(value: unknown) => void} */
                let first = () => {};
                window.ScoutMagicApi.getJson = vi.fn()
                    .mockImplementationOnce(() => new Promise((resolve) => { first = resolve; }))
                    .mockResolvedValue({ ok: true, status: 200, data: { ...DIVERGING, locations: ['Local'] } });
                chooseOne();
                document.dispatchEvent(new CustomEvent('point-picker:change'));
                await vi.runAllTimersAsync();
                first({ ok: true, status: 200, data: { ...DIVERGING, locations: ['Local'] } });
                await vi.runAllTimersAsync();

                expect(/** @type {HTMLInputElement} */ (document.getElementById('carpool-address')).value).toBe('Local');
            } finally {
                vi.useRealTimers();
            }
        });

        it('disables the box and says why when the organiser may not edit an event', async () => {
            buildForm({ address: 'Les Marnières (Ohain)' });
            await load();
            sync().checked = true;

            await answer({ ...DIVERGING, blocked: ['Fête'], blocked_message: 'Vous ne pouvez pas modifier cet évènement.' }, chooseOne);

            expect(sync().disabled).toBe(true);
            expect(sync().checked).toBe(false);
            const refusal = document.querySelector('[data-carpool-sync-blocked]');
            expect(refusal.classList.contains('d-none')).toBe(false);
            expect(refusal.textContent).toBe('Vous ne pouvez pas modifier cet évènement.');
        });

        it('hides the zone once the places agree', async () => {
            buildForm({ address: 'Local' });
            await load();

            await answer({ ...DIVERGING, diverging: [] }, chooseOne);

            expect(zone().classList.contains('d-none')).toBe(true);
        });

        it('takes the point an event already has instead of asking the map service', async () => {
            const leaflet = stubLeaflet();
            buildForm({ locate: true });
            await load();
            window.ScoutMagicApi.getJson = vi.fn().mockResolvedValue({
                ok: true,
                status: 200,
                data: {
                    ...DIVERGING,
                    diverging: [],
                    points: [{ location: 'Local', latitude: 50.704128, longitude: 4.452134, manual: true }],
                },
            });
            chooseOne();
            await vi.waitFor(() => expect(value('carpool-address')).toBe('Local'));

            expect(value('carpool-latitude')).toBe('50.704128');
            expect(value('carpool-longitude')).toBe('4.452134');
            // A human's point stays a human's.
            expect(value('carpool-latitude') && document.querySelector('[data-point-picker-manual]').value).toBe('1');
            expect(leaflet.markers.length).toBeGreaterThan(0);
            const urls = window.ScoutMagicApi.getJson.mock.calls.map((call) => call[0]);
            expect(urls.some((url) => url.startsWith('/covoiturage/organiser/adresse'))).toBe(false);
        });
    });
});
