// Isolated JavaScript unit test — jsdom DOM only, fetch never reached:
// window.ScoutMagicApi.postJson is stubbed. Exercises the REAL
// public/assets/js/rental-block-days.js (imported below, never
// reimplemented): blocking dates on the managed calendar (#708, IT-07).
import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    daysToChange,
    gestureDays,
    lastDayOf,
    modeFor,
    nextDay,
    strokeIntent,
    summaryFor,
    wireBlockCalendar,
} from '../../public/assets/js/rental-block-days.js';

describe('gestureDays', () => {
    it('covers every day between the first and the current one, either way round', () => {
        expect(gestureDays('2027-07-10', '2027-07-12', '2027-07', '2027-07-01'))
            .toEqual(['2027-07-10', '2027-07-11', '2027-07-12']);
        expect(gestureDays('2027-07-12', '2027-07-10', '2027-07', '2027-07-01'))
            .toEqual(['2027-07-10', '2027-07-11', '2027-07-12']);
    });

    it('stops at the edge of the month', () => {
        expect(gestureDays('2027-07-30', '2027-08-02', '2027-07', '2027-07-01'))
            .toEqual(['2027-07-30', '2027-07-31']);
    });

    it('leaves past days out', () => {
        expect(gestureDays('2027-07-08', '2027-07-11', '2027-07', '2027-07-10'))
            .toEqual(['2027-07-10', '2027-07-11']);
    });
});

describe('modeFor and daysToChange', () => {
    it('lets the first day decide the mode', () => {
        expect(modeFor(false)).toBe('block');
        expect(modeFor(true)).toBe('release');
    });

    it('only changes the days the mode applies to', () => {
        const blocked = new Set(['2027-07-11']);
        const isBlocked = (day) => blocked.has(day);

        expect(daysToChange(['2027-07-10', '2027-07-11'], 'block', isBlocked)).toEqual(['2027-07-10']);
        expect(daysToChange(['2027-07-10', '2027-07-11'], 'release', isBlocked)).toEqual(['2027-07-11']);
    });
});

describe('dates and words', () => {
    it('walks across months and knows their last day', () => {
        expect(nextDay('2027-07-31')).toBe('2027-08-01');
        expect(lastDayOf('2028-02')).toBe('2028-02-29');
    });

    it('says what a gesture did', () => {
        expect(summaryFor(1, 'block')).toBe('1 jour bloqué');
        expect(summaryFor(5, 'block')).toBe('5 jours bloqués');
        expect(summaryFor(2, 'release')).toBe('2 jours remis en location');
        // A gesture the server found nothing to do for is not « 1 jour ».
        expect(summaryFor(0, 'block')).toBe('Rien n\'a changé : ces dates étaient déjà dans cet état.');
    });
});

describe('strokeIntent', () => {
    it('waits for a few pixels, never for time', () => {
        expect(strokeIntent(0, 0)).toBeNull();
        expect(strokeIntent(5, -5)).toBeNull();
    });

    it('reads a sideways or diagonal start as a selection', () => {
        expect(strokeIntent(12, 0)).toBe('select');
        expect(strokeIntent(-12, 3)).toBe('select');
        expect(strokeIntent(10, 10)).toBe('select');
    });

    it('leaves a clearly vertical start to the page scroll', () => {
        expect(strokeIntent(0, 12)).toBe('scroll');
        expect(strokeIntent(3, -20)).toBe('scroll');
    });
});

describe('wireBlockCalendar', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let postJson;
    /** @type {ReturnType<typeof vi.fn>} */
    let toast;

    // Two weeks of seven days, one row each: x picks the weekday, y the
    // week, as on the real grid.
    const weeks = [
        ['2027-07-05', '2027-07-06', '2027-07-07', '2027-07-08', '2027-07-09', '2027-07-10', '2027-07-11'],
        ['2027-07-12', '2027-07-13', '2027-07-14', '2027-07-15', '2027-07-16', '2027-07-17', '2027-07-18'],
    ];

    function render(blocked = []) {
        const days = [...weeks.flat(), '2027-08-01'];
        document.body.innerHTML = `
            <div id="rental-block-calendar" data-month="2027-07" data-today="2027-07-07"
                 data-url="/mes-locations/local/calendrier/jours">
                ${days.map((d) => `<button type="button" data-date="${d}"${blocked.includes(d) ? ' data-unit-block="1"' : ''}>${d}</button>`).join('')}
            </div>`;
        const root = /** @type {HTMLElement} */ (document.getElementById('rental-block-calendar'));
        wireBlockCalendar(root);
        document.elementFromPoint = vi.fn((x, y) => {
            const day = weeks[Math.floor(y / 40)]?.[Math.floor(x / 40)];
            return day ? cell(day) : document.body;
        });

        return root;
    }

    function cell(day) {
        return /** @type {HTMLElement} */ (document.querySelector(`[data-date="${day}"]`));
    }

    /** Where a day sits on the fake grid, in its middle. */
    function at(day) {
        const week = weeks.findIndex((w) => w.includes(day));
        return { clientX: weeks[week].indexOf(day) * 40 + 20, clientY: week * 40 + 20 };
    }

    function pointer(type, target, extra = {}) {
        const event = new Event(type, { bubbles: true, cancelable: true });
        Object.assign(event, { button: 0, pointerId: 1, pointerType: 'mouse', clientX: 0, clientY: 0 }, extra);
        target.dispatchEvent(event);
    }

    function touchmove(target) {
        const event = new Event('touchmove', { bubbles: true, cancelable: true });
        target.dispatchEvent(event);
        return event;
    }

    const finger = (day, extra = {}) => ({ pointerType: 'touch', ...at(day), ...extra });

    beforeEach(() => {
        // Each test wires a fresh grid, but the earlier ones keep their
        // document listeners: a gesture a test left open must not end in
        // the next one.
        pointer('pointercancel', document.body, { pointerType: 'touch' });
        postJson = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            data: { success: true, changed: { '2027-07-11': null } },
        });
        toast = vi.fn();
        window.ScoutMagicApi = { postJson };
        window.ScoutMagicToast = { show: toast };
    });

    it('blocks one day on a click, and the grid shows it at once', async () => {
        render();
        cell('2027-07-11').click();

        expect(cell('2027-07-11').dataset.unitBlock).toBe('1');
        expect(postJson).toHaveBeenCalledWith('/mes-locations/local/calendrier/jours', { mode: 'block', days: ['2027-07-11'] });
        await vi.waitFor(() => expect(toast).toHaveBeenCalled());
        // A report, nothing to press: changing one's mind is another gesture.
        expect(toast).toHaveBeenCalledWith('1 jour bloqué', { variant: 'success' });
    });

    it('releases a day the unit already blocks', () => {
        render(['2027-07-11']);
        cell('2027-07-11').click();

        expect(cell('2027-07-11').dataset.unitBlock).toBeUndefined();
        expect(postJson).toHaveBeenCalledWith(expect.any(String), { mode: 'release', days: ['2027-07-11'] });
    });

    it('ignores past days and the next month', () => {
        render();
        cell('2027-07-06').click();
        cell('2027-08-01').click();

        expect(postJson).not.toHaveBeenCalled();
    });

    it('puts the grid back and says why when the server refuses', async () => {
        postJson.mockResolvedValue({ ok: false, status: 422, data: { success: false, error: 'Refusé.' } });
        render();
        cell('2027-07-11').click();

        await vi.waitFor(() => expect(toast).toHaveBeenCalledWith('Refusé.', { variant: 'error' }));
        expect(cell('2027-07-11').dataset.unitBlock).toBeUndefined();
    });

    it('puts the grid back when the request never reaches the server', async () => {
        postJson.mockRejectedValue(new TypeError('Failed to fetch'));
        render();
        cell('2027-07-11').click();

        await vi.waitFor(() => expect(toast).toHaveBeenCalledWith(
            'Erreur réseau : les dates n\'ont pas été enregistrées.',
            { variant: 'error' }
        ));
        expect(cell('2027-07-11').dataset.unitBlock).toBeUndefined();
    });

    it('says so, as information, when the server changed nothing', async () => {
        postJson.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, changed: {} } });
        render();
        cell('2027-07-11').click();

        await vi.waitFor(() => expect(toast).toHaveBeenCalled());
        expect(toast).toHaveBeenCalledWith(summaryFor(0, 'block'), { variant: 'info' });
    });

    it('reports the days the server changed, not the ones asked', async () => {
        postJson.mockResolvedValueOnce({
            ok: true,
            status: 200,
            data: { success: true, changed: { '2027-07-09': null, '2027-07-10': null } },
        });
        render();
        pointer('pointerdown', cell('2027-07-08'), at('2027-07-08'));
        pointer('pointermove', cell('2027-07-08'), { buttons: 1, ...at('2027-07-10') });
        pointer('pointerup', document.body, at('2027-07-10'));

        await vi.waitFor(() => expect(toast).toHaveBeenCalledWith('2 jours bloqués', { variant: 'success' }));
    });

    it('treats a mouse drag as one gesture, sent once at release', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), at('2027-07-08'));
        pointer('pointermove', root, { buttons: 1, ...at('2027-07-10') });
        pointer('pointerup', cell('2027-07-10'), at('2027-07-10'));
        // The click the browser fires after the drag must not toggle again.
        cell('2027-07-10').click();

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson).toHaveBeenCalledWith(expect.any(String), {
            mode: 'block',
            days: ['2027-07-08', '2027-07-09', '2027-07-10'],
        });
    });

    it('ends a mouse drag released past the edge of the calendar', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), at('2027-07-08'));
        pointer('pointermove', root, { buttons: 1, ...at('2027-07-10') });
        pointer('pointerup', document.body, { clientX: 999, clientY: 999 });

        expect(postJson).toHaveBeenCalledWith(expect.any(String), {
            mode: 'block',
            days: ['2027-07-08', '2027-07-09', '2027-07-10'],
        });
        expect(root.classList.contains('is-selecting')).toBe(false);
        // Nothing to swallow: the next click on a day is its own.
        cell('2027-07-09').click();
        expect(postJson).toHaveBeenCalledTimes(2);
    });

    it('drops a mouse gesture whose button is no longer held', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), at('2027-07-08'));
        pointer('pointermove', root, { buttons: 0, ...at('2027-07-10') });

        expect(root.classList.contains('is-selecting')).toBe(false);
        expect(root.querySelector('.is-gesture')).toBeNull();
    });

    it('selects at the first sideways move of a finger, without waiting', () => {
        vi.useFakeTimers();
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), finger('2027-07-08'));
        pointer('pointermove', root, finger('2027-07-09'));

        // No timer to run out: the selection is on screen already.
        expect(vi.getTimerCount()).toBe(0);
        vi.useRealTimers();
        expect(root.classList.contains('is-selecting')).toBe(true);
        expect([...root.querySelectorAll('.is-gesture')].map((c) => c.dataset.date))
            .toEqual(['2027-07-08', '2027-07-09']);
        // From here the finger owns the stroke: the page does not scroll.
        expect(touchmove(cell('2027-07-09')).defaultPrevented).toBe(true);
    });

    it('carries a finger selection across weeks, sent once at release', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-09'), finger('2027-07-09'));
        pointer('pointermove', root, finger('2027-07-10'));
        // Then down to the next row, and further along it.
        pointer('pointermove', root, finger('2027-07-13'));
        expect(touchmove(root).defaultPrevented).toBe(true);
        pointer('pointermove', root, finger('2027-07-14'));
        pointer('pointerup', root, finger('2027-07-14'));

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson).toHaveBeenCalledWith(expect.any(String), {
            mode: 'block',
            days: ['2027-07-09', '2027-07-10', '2027-07-11', '2027-07-12', '2027-07-13', '2027-07-14'],
        });
    });

    it('selects backwards from the first day too', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-14'), finger('2027-07-14'));
        pointer('pointermove', root, finger('2027-07-13'));
        pointer('pointermove', root, finger('2027-07-10'));
        pointer('pointerup', root, finger('2027-07-10'));

        expect(postJson).toHaveBeenCalledWith(expect.any(String), {
            mode: 'block',
            days: ['2027-07-10', '2027-07-11', '2027-07-12', '2027-07-13', '2027-07-14'],
        });
    });

    it('lets the first day decide over mixed days, and leaves the others be', () => {
        const root = render(['2027-07-08', '2027-07-10']);

        pointer('pointerdown', cell('2027-07-08'), finger('2027-07-08'));
        pointer('pointermove', root, finger('2027-07-10'));
        pointer('pointerup', root, finger('2027-07-10'));

        // 08 was blocked: the gesture releases, and 09, already free, stays out.
        expect(postJson).toHaveBeenCalledWith(expect.any(String), {
            mode: 'release',
            days: ['2027-07-08', '2027-07-10'],
        });
    });

    it('stops a finger selection at the edge of the month and at today', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), finger('2027-07-08'));
        pointer('pointermove', root, finger('2027-07-07'));
        // Over a past day: the selection keeps the last day it could take.
        pointer('pointermove', root, finger('2027-07-05'));
        pointer('pointerup', root, finger('2027-07-05'));

        expect(postJson).toHaveBeenCalledWith(expect.any(String), {
            mode: 'block',
            days: ['2027-07-07', '2027-07-08'],
        });
    });

    it('lets a vertical swipe scroll the page instead of selecting', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), finger('2027-07-08'));
        pointer('pointermove', root, finger('2027-07-08', { clientY: at('2027-07-08').clientY + 30 }));

        expect(root.classList.contains('is-selecting')).toBe(false);
        expect(touchmove(root).defaultPrevented).toBe(false);
        // The browser takes the stroke for its scroll.
        pointer('pointercancel', document.body, { pointerType: 'touch' });
        pointer('pointerup', root, finger('2027-07-15'));

        expect(postJson).not.toHaveBeenCalled();
    });

    it('decides nothing while the finger has barely moved', () => {
        const root = render();
        const start = finger('2027-07-08');

        pointer('pointerdown', cell('2027-07-08'), start);
        pointer('pointermove', root, { ...start, clientX: start.clientX + 3, clientY: start.clientY + 3 });

        expect(root.classList.contains('is-selecting')).toBe(false);
        expect(touchmove(root).defaultPrevented).toBe(false);
    });

    it('drops a finger selection the browser cancels', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), finger('2027-07-08'));
        pointer('pointermove', root, finger('2027-07-10'));
        pointer('pointercancel', document.body, { pointerType: 'touch' });
        pointer('pointerup', root, finger('2027-07-10'));

        expect(root.classList.contains('is-selecting')).toBe(false);
        expect(root.querySelector('.is-gesture')).toBeNull();
        expect(postJson).not.toHaveBeenCalled();
    });

    it('toggles a tapped day once', () => {
        render();

        pointer('pointerdown', cell('2027-07-10'), finger('2027-07-10'));
        pointer('pointerup', cell('2027-07-10'), finger('2027-07-10'));
        cell('2027-07-10').click();

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson).toHaveBeenCalledWith(expect.any(String), { mode: 'block', days: ['2027-07-10'] });
    });

    it('swallows the click a short finger stroke still raises', () => {
        const root = render();
        const start = finger('2027-07-10');

        pointer('pointerdown', cell('2027-07-10'), start);
        // Sideways, but within the same day: a one-day selection.
        pointer('pointermove', root, { ...start, clientX: start.clientX + 10 });
        pointer('pointerup', cell('2027-07-10'), { ...start, clientX: start.clientX + 10 });
        cell('2027-07-10').click();

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson).toHaveBeenCalledWith(expect.any(String), { mode: 'block', days: ['2027-07-10'] });
    });

    it('swallows no tap after a finger drag that raised no click', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), finger('2027-07-08'));
        pointer('pointermove', root, finger('2027-07-10'));
        pointer('pointerup', root, finger('2027-07-10'));
        // The next tap is a press of its own, then its click.
        pointer('pointerdown', cell('2027-07-14'), finger('2027-07-14'));
        pointer('pointerup', cell('2027-07-14'), finger('2027-07-14'));
        cell('2027-07-14').click();

        expect(postJson).toHaveBeenCalledTimes(2);
        expect(postJson).toHaveBeenLastCalledWith(expect.any(String), { mode: 'block', days: ['2027-07-14'] });
    });

    it('lets the keyboard toggle a day right after a finger drag', () => {
        const root = render();

        pointer('pointerdown', cell('2027-07-08'), finger('2027-07-08'));
        pointer('pointermove', root, finger('2027-07-10'));
        pointer('pointerup', cell('2027-07-10'), finger('2027-07-10'));
        cell('2027-07-14').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        cell('2027-07-14').click();

        expect(postJson).toHaveBeenCalledTimes(2);
    });
});
