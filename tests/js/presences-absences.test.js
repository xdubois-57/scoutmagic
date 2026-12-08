// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP
// server, no MySQL, no real network: fetch is mocked. Exercises the REAL
// implementation in public/assets/js/presences-absences.js and the search
// it shares with the staff's register (presences-search.js), imported
// below and never reimplemented here. Both are IIFEs reading the DOM at
// import time, so each test builds its fixture first and then imports
// them via vi.resetModules() + await import().
//
// The fixture mirrors modules/presences/views/absences.html.twig: the
// search block, and one card with one child's row.
import { beforeEach, describe, expect, it, vi } from 'vitest';

const PAGE = `
    <div id="absences-search">
        <input type="text" id="absences-search-input">
        <div class="list-group d-none" id="absences-search-results"></div>
    </div>
    <div id="absences-list">
        <section class="card">
            <div class="absence-row" data-event-id="101" data-member-id="7">
                <input class="form-check-input absence-excuse" type="checkbox" role="switch" id="absence-101-7-excuse">
                <p class="d-none" data-role="excuse-meta"></p>
                <p data-role="hint">Vous pouvez excuser jusqu'au 11/12/2026 à 14:00.</p>
                <div class="d-none" data-role="warning"><span data-role="warning-text"></span></div>
                <textarea class="form-control absence-comment" id="absence-101-7-comment"></textarea>
                <p class="d-none" data-role="comment-meta"></p>
            </div>
        </section>
    </div>`;

const EXCUSED_ROW = {
    excused: true,
    excuse_locked: false,
    excuse_meta: 'Excusé par Marie Dupont le 08/12/2026 à 10:00.',
    hint: 'Vous pouvez excuser jusqu\'au 11/12/2026 à 14:00.',
    warning: null,
    comment: '',
    comment_locked: false,
    comment_meta: null,
};

const LATE_ROW = {
    excused: false,
    excuse_locked: true,
    excuse_meta: null,
    hint: null,
    warning: 'Trop tard pour excuser en ligne (délai : 11/12/2026 à 14:00). Prévenez le staff : meute@example.org.',
    comment: 'Déjà écrit',
    comment_locked: false,
    comment_meta: 'Écrit par Jean Dupont le 07/12/2026 à 21:15.',
};

function jsonResponse(body, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
}

describe('presences-absences.js', () => {
    beforeEach(() => {
        vi.resetModules();
        vi.useRealTimers();
        document.head.innerHTML = '<meta name="csrf-token" content="tok-123">';
        document.body.innerHTML = PAGE;
        window.ScoutMagicToast = { show: vi.fn() };
        global.fetch = vi.fn(() => jsonResponse({ success: true, message: 'Léa Dupont : absence signalée.', row: EXCUSED_ROW }));
    });

    async function boot() {
        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/presences-search.js');
        await import('../../public/assets/js/presences-absences.js');
    }

    const toggle = () => document.getElementById('absence-101-7-excuse');
    const comment = () => document.getElementById('absence-101-7-comment');
    const role = (name) => document.querySelector('[data-role="' + name + '"]');
    const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
    const lastCall = () => fetch.mock.calls[fetch.mock.calls.length - 1];
    const lastBody = () => JSON.parse(lastCall()[1].body);

    function flip(checked) {
        toggle().checked = checked;
        toggle().dispatchEvent(new Event('change', { bubbles: true }));
    }

    // A fetch whose answers the test releases one by one, in its order.
    function deferredFetch() {
        const answers = [];
        global.fetch = vi.fn(() => new Promise((resolve) => answers.push(resolve)));
        return (body, status = 200) => answers.shift()({
            ok: status < 400, status, json: () => Promise.resolve(body),
        });
    }

    function leave(text) {
        comment().value = text;
        comment().dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
    }

    it('does nothing at all on a page without the list or the search', async () => {
        document.body.innerHTML = '<p>Une autre page</p>';
        await expect(boot()).resolves.not.toThrow();
        expect(fetch).not.toHaveBeenCalled();
    });

    describe('the switch', () => {
        it('saves on change, with the meeting, the child and the CSRF token', async () => {
            await boot();

            flip(true);
            await flush();

            expect(lastCall()[0]).toBe('/presences/absences/excuse');
            expect(lastBody()).toMatchObject({ event_id: 101, member_id: 7, excused: true, _csrf_token: 'tok-123' });
        });

        it('announces the state the server painted, and the one a network failure restored', async () => {
            // nav.js is not loaded here: stand in for its helper, which is
            // what the page calls after writing .checked without an event.
            window.ScoutMagicNav = {
                syncSwitchAriaChecked: (input) => input.setAttribute('aria-checked', input.checked ? 'true' : 'false'),
            };
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Refusé.', row: LATE_ROW }, 409));
            await boot();
            toggle().setAttribute('aria-checked', 'true');

            flip(true);
            await flush();
            expect(toggle().checked).toBe(false);
            expect(toggle().getAttribute('aria-checked')).toBe('false');

            toggle().disabled = false;
            global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
            flip(true);
            await flush();
            expect(toggle().checked).toBe(false);
            expect(toggle().getAttribute('aria-checked')).toBe('false');
        });

        it('says what was done and paints who did it', async () => {
            await boot();

            flip(true);
            await flush();

            expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Léa Dupont : absence signalée.', { variant: 'success' });
            expect(role('excuse-meta').textContent).toBe('Excusé par Marie Dupont le 08/12/2026 à 10:00.');
            expect(role('excuse-meta').classList.contains('d-none')).toBe(false);
        });

        it('says a beat later that the staff was told of a late change, and only then', async () => {
            global.fetch = vi.fn(() => jsonResponse({
                success: true,
                message: 'Léa Dupont : absence signalée.',
                notice: 'Changement tardif : le staff de la section est notifié.',
                row: EXCUSED_ROW,
            }));
            await boot();
            vi.useFakeTimers();

            flip(true);
            await vi.advanceTimersByTimeAsync(0);
            expect(window.ScoutMagicToast.show).toHaveBeenCalledTimes(1);

            await vi.advanceTimersByTimeAsync(400);
            expect(window.ScoutMagicToast.show).toHaveBeenLastCalledWith(
                'Changement tardif : le staff de la section est notifié.', { variant: 'info' }
            );

            global.fetch = vi.fn(() => jsonResponse({ success: true, message: 'Léa Dupont : excuse retirée.', notice: null, row: EXCUSED_ROW }));
            flip(false);
            await vi.advanceTimersByTimeAsync(1000);
            expect(window.ScoutMagicToast.show).toHaveBeenCalledTimes(3);
            expect(window.ScoutMagicToast.show).toHaveBeenLastCalledWith('Léa Dupont : excuse retirée.', { variant: 'success' });
        });

        it('puts the screen back in the real state when the server refuses', async () => {
            global.fetch = vi.fn(() => jsonResponse({
                success: false,
                error: 'Trop tard pour excuser en ligne : le délai est passé.',
                row: LATE_ROW,
            }, 409));
            await boot();

            flip(true);
            await flush();

            expect(toggle().checked).toBe(false);
            expect(toggle().disabled).toBe(true);
            expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Trop tard pour excuser en ligne : le délai est passé.', { variant: 'error' });
            expect(role('warning').classList.contains('d-none')).toBe(false);
            expect(role('warning-text').textContent).toContain('Prévenez le staff : meute@example.org');
            expect(role('hint').classList.contains('d-none')).toBe(true);
        });

        it('does not rewrite a word that was being typed when the switch is refused', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Refusé.', row: LATE_ROW }, 409));
            await boot();
            comment().value = 'En cours de frappe';

            flip(true);
            await flush();

            expect(comment().value).toBe('En cours de frappe');
        });

        it('goes back to where it was when the network fails', async () => {
            global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
            await boot();

            flip(true);
            await flush();

            expect(toggle().checked).toBe(false);
            expect(window.ScoutMagicToast.show).toHaveBeenCalledWith(
                'Erreur réseau : la modification n\'a pas été enregistrée.',
                { variant: 'error' }
            );
        });

        it('sends a second change only once the first is answered, and paints the last answer only', async () => {
            const answer = deferredFetch();
            await boot();

            flip(true);
            await flush();
            flip(false);
            await flush();
            expect(fetch).toHaveBeenCalledTimes(1);

            answer({ success: true, message: 'Signalée.', row: EXCUSED_ROW });
            await flush();
            expect(fetch).toHaveBeenCalledTimes(2);
            expect(lastBody()).toMatchObject({ excused: false });
            expect(toggle().checked).toBe(false);

            answer({ success: true, message: 'Retirée.', row: { ...EXCUSED_ROW, excused: false, excuse_meta: null } });
            await flush();
            expect(toggle().checked).toBe(false);
            expect(role('excuse-meta').classList.contains('d-none')).toBe(true);
        });
    });

    describe('a word left unchanged behind the switch', () => {
        it('still paints the switch\'s answer once nothing else is sent', async () => {
            const answer = deferredFetch();
            await boot();

            flip(true);
            await flush();
            comment().dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
            await flush();

            answer({ success: true, message: 'Signalée.', row: EXCUSED_ROW });
            await flush();

            expect(fetch).toHaveBeenCalledTimes(1);
            expect(role('excuse-meta').textContent).toBe('Excusé par Marie Dupont le 08/12/2026 à 10:00.');
            expect(role('excuse-meta').classList.contains('d-none')).toBe(false);
        });
    });

    describe('the word', () => {
        it('saves after a pause in typing, not on every key', async () => {
            vi.useFakeTimers();
            global.fetch = vi.fn(() => jsonResponse({ success: true, message: 'Mot enregistré.', row: EXCUSED_ROW }));
            await boot();

            comment().value = 'Fiè';
            comment().dispatchEvent(new Event('input', { bubbles: true }));
            comment().value = 'Fièvre';
            comment().dispatchEvent(new Event('input', { bubbles: true }));
            expect(fetch).not.toHaveBeenCalled();

            await vi.runAllTimersAsync();

            expect(fetch).toHaveBeenCalledTimes(1);
            expect(lastCall()[0]).toBe('/presences/absences/mot');
            expect(lastBody()).toMatchObject({ event_id: 101, member_id: 7, comment: 'Fièvre' });
            expect(window.ScoutMagicToast.show).toHaveBeenCalledWith('Mot enregistré.', { variant: 'success' });
        });

        it('saves when the field is left, and not twice for the same text', async () => {
            await boot();

            comment().value = 'Je viens à 16 h';
            comment().dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
            await flush();
            comment().dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
            await flush();

            expect(fetch).toHaveBeenCalledTimes(1);
        });

        it('never has two saves of the word in flight, and sends the latest text last', async () => {
            const answer = deferredFetch();
            await boot();

            leave('A');
            await flush();
            leave('AB');
            await flush();
            leave('ABC');
            await flush();
            expect(fetch).toHaveBeenCalledTimes(1);

            answer({ success: true, message: 'Mot enregistré.', row: { ...EXCUSED_ROW, comment: 'A' } });
            await flush();
            expect(fetch).toHaveBeenCalledTimes(2);
            expect(lastBody()).toMatchObject({ comment: 'ABC' });

            answer({ success: true, message: 'Mot enregistré.', row: { ...EXCUSED_ROW, comment: 'ABC' } });
            await flush();
            expect(fetch).toHaveBeenCalledTimes(2);
            expect(comment().value).toBe('ABC');
        });

        it('sends the deletion when the field is cleared while the first word is in flight', async () => {
            const answer = deferredFetch();
            await boot();

            leave('A');
            await flush();
            leave('');
            await flush();

            answer({ success: true, message: 'Mot enregistré.', row: { ...EXCUSED_ROW, comment: 'A' } });
            await flush();

            expect(fetch).toHaveBeenCalledTimes(2);
            expect(lastBody()).toMatchObject({ comment: '' });
        });

        it('leaves an untouched field alone', async () => {
            await boot();

            comment().dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
            await flush();

            expect(fetch).not.toHaveBeenCalled();
        });

        it('puts back the stored word when the meeting is over', async () => {
            global.fetch = vi.fn(() => jsonResponse({
                success: false,
                error: 'La réunion est terminée : plus rien ne peut changer.',
                row: { ...LATE_ROW, comment_locked: true },
            }, 409));
            await boot();

            comment().value = 'Trop tard';
            comment().dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
            await flush();

            expect(comment().value).toBe('Déjà écrit');
            expect(comment().disabled).toBe(true);
            expect(role('comment-meta').textContent).toBe('Écrit par Jean Dupont le 07/12/2026 à 21:15.');
        });
    });

    describe('the search', () => {
        const ANSWER = {
            success: true,
            meetings: [{ url: '/presences/absences?evenement=101', label: '12/12/2026 — Jeux de Noël', detail: 'Louveteaux' }],
            children: [{ url: '/presences/absences?enfant=7', label: 'Léa Dupont', detail: 'Louveteaux' }],
            sections: [{ url: '/presences/absences?section=4', label: 'Meute Seeonee', detail: '' }],
        };
        const panel = () => document.getElementById('absences-search-results');

        it('asks the server for this page, and groups meetings, children and sections', async () => {
            global.fetch = vi.fn(() => jsonResponse(ANSWER));
            await boot();

            document.getElementById('absences-search-input').dispatchEvent(new Event('focus'));
            await flush();

            expect(lastCall()[0]).toBe('/presences/absences/recherche?q=');
            const headings = Array.from(panel().querySelectorAll('p')).map((p) => p.textContent);
            expect(headings).toEqual(['Réunions', 'Enfants', 'Sections']);
            expect(Array.from(panel().querySelectorAll('a')).map((a) => a.getAttribute('href'))).toEqual([
                '/presences/absences?evenement=101',
                '/presences/absences?enfant=7',
                '/presences/absences?section=4',
            ]);
        });

        it('says so when nothing among the children\'s meetings matches', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: true, meetings: [], children: [], sections: [] }));
            await boot();

            document.getElementById('absences-search-input').dispatchEvent(new Event('focus'));
            await flush();

            expect(panel().textContent).toContain('Aucun résultat parmi les réunions à venir de vos enfants.');
        });

        it('never follows anything but a path of this site', async () => {
            global.fetch = vi.fn(() => jsonResponse({
                success: true,
                meetings: [{ url: 'javascript:alert(1)', label: '<img src=x onerror=alert(1)>', detail: '' }],
                children: [],
                sections: [],
            }));
            await boot();

            document.getElementById('absences-search-input').dispatchEvent(new Event('focus'));
            await flush();

            expect(panel().querySelector('a').getAttribute('href')).toBe('#');
            expect(panel().querySelector('img')).toBeNull();
        });
    });
});
