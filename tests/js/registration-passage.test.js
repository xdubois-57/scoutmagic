// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP
// server, no MySQL, no real network: fetch is mocked. Exercises the REAL
// implementation in public/assets/js/registration-passage.js (imported
// below, never reimplemented here). That file is an IIFE that reads the
// DOM at import time, so each test builds its fixture first and then
// imports the module via vi.resetModules() + await import().
//
// The fixture mirrors modules/registration/views/passage.html.twig: two
// rows from the two different tables of that page — a future member's
// intended section, and a current member's destination section — which
// carry different endpoints and different field names in data-*, and go
// through the same handler.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

function row(endpoint, field, id) {
    return `
        <tr><td>
            <select class="passage-select" data-endpoint="${endpoint}" data-field="${field}">
                <option value="0">—</option>
                <option value="${id}" selected>Louveteaux</option>
                <option value="${id + 100}">Louveteaux B</option>
            </select>
        </td></tr>`;
}

/**
 * The statistics box (spec §8), as the server renders it: BOTH scopes
 * present, one of them hidden, and the arrivals warning next to the
 * switch. The browser never builds this — it only decides which half is
 * visible — so the fixture is markup, not a data structure.
 *
 * @param {string} projectedText
 * @param {string} arrivalsText
 */
function statisticsBox(projectedText = 'Louveteaux A · 12', arrivalsText = 'Louveteaux A · 3') {
    return `
        <div id="passage-statistics">
            <input type="radio" name="passage-stats-scope" id="passage-scope-projected" value="projected" checked>
            <input type="radio" name="passage-stats-scope" id="passage-scope-arrivals" value="arrivals">
            <div class="alert d-none" id="passage-arrivals-warning">Les animés qui restent…</div>
            <div class="passage-stats-scope" data-scope="projected">${projectedText}</div>
            <div class="passage-stats-scope" data-scope="arrivals" hidden>${arrivalsText}</div>
        </div>`;
}

/**
 * IT-17's planning block, as the server renders it under one line: the
 * staff's own two fields, an AI suggestion awaiting a human, and an
 * ambiguous « avec qui » name with its candidate picker.
 */
function planningBlock(memberId) {
    return `
        <tr><td>
            <div>
                <select class="passage-wish-select" data-endpoint="/passage/membre/${memberId}/souhait"
                        data-field="preferred_section_id">
                    <option value="0">— Non défini —</option>
                    <option value="9" selected>Éclaireurs A</option>
                </select>
            </div>
            <div>
                <textarea class="passage-note" data-endpoint="/passage/membre/${memberId}/note">Note.</textarea>
            </div>
            <div class="alert alert-warning passage-ai-suggestion" data-endpoint="/passage/membre/${memberId}/ia" data-reading="h1">
                <input type="checkbox" class="passage-ai-confirm">
            </div>
            <ul>
                <li class="passage-friend-wish" data-wish-id="5">
                    <select class="passage-friend-select">
                        <option value="31" selected>Martin Léo</option>
                        <option value="32">Dupont Léo</option>
                    </select>
                    <button type="button" class="passage-friend-save"
                            data-endpoint="/passage/souhait/5/rattacher">Rattacher</button>
                    <span class="form-text passage-friend-feedback"></span>
                </li>
            </ul>
        </td></tr>`;
}

/**
 * IT-18's toolbar, as the server renders it: the two buttons, the shared
 * feedback line, and the method radios that live in the dialog.
 */
function toolbar() {
    return `
        <div>
            <button type="button" id="passage-optimize-run" data-endpoint="/passage/optimiser">Répartir</button>
            <form data-confirm="Réinitialiser ?">
                <button type="button" id="passage-reset" data-endpoint="/passage/reinitialiser">Réinitialiser</button>
            </form>
            <span id="passage-optimize-feedback"></span>
            <input type="radio" name="passage-optimize-method" value="balanced" checked>
            <input type="radio" name="passage-optimize-method" value="wishes">
        </div>`;
}

const PAGE = `${toolbar()}${statisticsBox()}<table><tbody>
    ${row('/passage/inscription/12/section', 'intended_section_id', 4)}
    ${row('/passage/membre/77/destination', 'destination_section_id', 9)}
    ${planningBlock(77)}
</tbody></table>`;

function jsonResponse(body, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
}

describe('registration-passage.js', () => {
    beforeEach(() => {
        vi.resetModules();
        document.head.innerHTML = '<meta name="csrf-token" content="tok-123">';
        document.body.innerHTML = PAGE;
        global.fetch = vi.fn(() => jsonResponse({ success: true }));
        window.ScoutMagicToast = { show: vi.fn() };
    });

    async function boot() {
        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/registration-passage.js');
    }

    const cells = () => document.querySelectorAll('td');
    const cell = (i) => cells()[i];
    const pickerIn = (i) => cell(i).querySelector('.passage-select');
    /** Picks `value` in row `i`, the way a chief does: the change saves it. */
    const pick = (i, value) => {
        pickerIn(i).value = String(value);
        pickerIn(i).dispatchEvent(new Event('change'));
    };
    const toasted = (message, variant) =>
        expect(window.ScoutMagicToast.show).toHaveBeenCalledWith(message, { variant });
    const lastRequest = () => {
        const [url, opts] = fetch.mock.calls[fetch.mock.calls.length - 1];
        return { url, body: JSON.parse(opts.body) };
    };

    describe('entry guard', () => {
        it('does nothing at all on a page with no passage rows', async () => {
            document.body.innerHTML = '<p>Une autre page</p>';
            await expect(boot()).resolves.not.toThrow();
            expect(fetch).not.toHaveBeenCalled();
        });
    });

    describe('saving', () => {
        it('saves on change, each row to ITS OWN endpoint under ITS OWN field name', async () => {
            await boot();

            pick(0, 104);
            await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
            expect(lastRequest()).toEqual({
                url: '/passage/inscription/12/section',
                body: { intended_section_id: 104, _csrf_token: 'tok-123' },
            });

            pick(1, 0);
            await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
            expect(lastRequest()).toEqual({
                url: '/passage/membre/77/destination',
                body: { destination_section_id: 0, _csrf_token: 'tok-123' },
            });
        });

        it('has no « Enregistrer » button to press any more', async () => {
            await boot();

            expect(document.querySelector('.passage-save')).toBeNull();
        });

        it('locks the picker while it waits, then confirms with a toast', async () => {
            let settle;
            global.fetch = vi.fn(() => new Promise((resolve) => { settle = resolve; }));
            await boot();
            pick(0, 104);

            expect(pickerIn(0).disabled).toBe(true);

            // withDisabled() defers the call itself by a microtask.
            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            settle({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) });
            await vi.waitFor(() => toasted('Enregistré.', 'success'));
            expect(pickerIn(0).disabled).toBe(false);
            expect(pickerIn(0).value).toBe('104');
        });

        it('shows the server\'s own message on a refusal, and PUTS THE PICK BACK', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Section pleine.' }));
            await boot();
            pick(0, 104);

            await vi.waitFor(() => toasted('Section pleine.', 'error'));
            expect(pickerIn(0).value).toBe('4');
        });

        it('has a sentence of its own when the refusal carries none', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false }));
            await boot();
            pick(0, 104);

            await vi.waitFor(() => toasted("Erreur lors de l'enregistrement.", 'error'));
        });

        it('distinguishes a network failure from a refusal', async () => {
            global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
            await boot();
            pick(0, 104);

            await vi.waitFor(() => toasted('Erreur réseau.', 'error'));
            expect(pickerIn(0).value).toBe('4');
            expect(pickerIn(0).disabled).toBe(false);
        });

        it('reverts to the LAST SAVED pick, not the one the page loaded with', async () => {
            await boot();
            pick(0, 0);
            await vi.waitFor(() => toasted('Enregistré.', 'success'));

            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Non.' }));
            pick(0, 104);
            await vi.waitFor(() => toasted('Non.', 'error'));
            expect(pickerIn(0).value).toBe('0');
        });
    });

    describe('the statistics box', () => {
        const scopeBlock = (scope) => document.querySelector(`.passage-stats-scope[data-scope="${scope}"]`);
        const scopeRadio = (scope) => document.querySelector(`input[name="passage-stats-scope"][value="${scope}"]`);
        const warning = () => document.getElementById('passage-arrivals-warning');

        it('shows « Effectif projeté » and hides the other scope on load', async () => {
            await boot();

            expect(scopeBlock('projected').hidden).toBe(false);
            expect(scopeBlock('arrivals').hidden).toBe(true);
            expect(warning().classList.contains('d-none')).toBe(true);
        });

        it('swaps the visible scope and raises the warning with « Arrivées seules »', async () => {
            await boot();

            scopeRadio('arrivals').checked = true;
            scopeRadio('arrivals').dispatchEvent(new Event('change', { bubbles: true }));

            expect(scopeBlock('arrivals').hidden).toBe(false);
            expect(scopeBlock('projected').hidden).toBe(true);
            expect(warning().classList.contains('d-none')).toBe(false);
        });

        it('replaces the whole box with what the save answered', async () => {
            global.fetch = vi.fn(() => jsonResponse({
                success: true,
                statistics_html: statisticsBox('Louveteaux A · 13', 'Louveteaux A · 4'),
            }));
            await boot();

            pick(0, 104);
            await vi.waitFor(() => expect(scopeBlock('projected').textContent).toBe('Louveteaux A · 13'));
        });

        it('puts the reader back in the scope they were reading', async () => {
            // A chief working in « Arrivées seules » must not be thrown out
            // of it on every save — and the server always re-renders on the
            // default scope, so the choice has to be restored here.
            global.fetch = vi.fn(() => jsonResponse({
                success: true,
                statistics_html: statisticsBox('projeté frais', 'arrivées fraîches'),
            }));
            await boot();

            scopeRadio('arrivals').checked = true;
            scopeRadio('arrivals').dispatchEvent(new Event('change', { bubbles: true }));

            pick(0, 104);
            await vi.waitFor(() => expect(scopeBlock('arrivals').textContent).toBe('arrivées fraîches'));
            expect(scopeRadio('arrivals').checked).toBe(true);
            expect(scopeBlock('arrivals').hidden).toBe(false);
            expect(scopeBlock('projected').hidden).toBe(true);
            expect(warning().classList.contains('d-none')).toBe(false);
        });

        it('leaves the box alone when the answer carries none', async () => {
            // A save that did not bring statistics back (an older response
            // shape, a refusal) must not blank the box.
            global.fetch = vi.fn(() => jsonResponse({ success: true }));
            await boot();

            pick(0, 104);
            await vi.waitFor(() => toasted('Enregistré.', 'success'));
            expect(scopeBlock('projected').textContent).toBe('Louveteaux A · 12');
        });

        it('does not break a page that has no box at all', async () => {
            document.body.innerHTML = `<table><tbody>${row('/passage/inscription/12/section', 'intended_section_id', 4)}</tbody></table>`;
            global.fetch = vi.fn(() => jsonResponse({ success: true, statistics_html: statisticsBox() }));

            await expect(boot()).resolves.not.toThrow();
            pick(0, 104);
            await vi.waitFor(() => toasted('Enregistré.', 'success'));
        });
    });

    describe('optimising and resetting (IT-18)', () => {
        const feedback = () => document.getElementById('passage-optimize-feedback');

        beforeEach(() => {
            vi.useFakeTimers();
            // The two handlers reload the page on success; jsdom has no
            // navigation, so the call is observed rather than performed.
            delete window.location;
            window.location = { reload: vi.fn() };
            window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
        });

        afterEach(() => {
            // A successful optimisation leaves a delayed reload pending.
            // It must not outlive this test's DOM or run in the next test.
            vi.clearAllTimers();
            vi.useRealTimers();
        });

        it('sends the method the chief chose', async () => {
            await boot();
            document.querySelector('input[value="wishes"]').checked = true;

            document.getElementById('passage-optimize-run').click();

            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(lastRequest()).toEqual({
                url: '/passage/optimiser',
                body: { method: 'wishes', _csrf_token: 'tok-123' },
            });
        });

        it('says how many were placed, and repeats the warnings the server sent', async () => {
            global.fetch = vi.fn(() => jsonResponse({
                success: true,
                placed: 7,
                warnings: ["Écart d'effectif de 38 %, au-delà de la limite."],
            }));
            await boot();

            document.getElementById('passage-optimize-run').click();

            await vi.waitFor(() => expect(feedback().textContent).toContain('7 personnes réparties.'));
            expect(feedback().textContent).toContain("Écart d'effectif de 38 %");
            expect(feedback().classList.contains('text-danger')).toBe(true);
        });

        it('says how many comments the AI read first, when it read any', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: true, placed: 3, reviewed: 2, warnings: [] }));
            await boot();

            document.getElementById('passage-optimize-run').click();

            await vi.waitFor(() =>
                expect(feedback().textContent).toBe('2 commentaires relus, 3 personnes réparties.'));
        });

        it('shows the result before reloading the page after a delay', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: true, placed: 2, warnings: [] }));
            await boot();

            document.getElementById('passage-optimize-run').click();

            await vi.waitFor(() => expect(feedback().textContent).toBe('2 personnes réparties.'));
            expect(window.location.reload).not.toHaveBeenCalled();

            await vi.runOnlyPendingTimersAsync();

            expect(window.location.reload).toHaveBeenCalledTimes(1);
        });

        it('does not reload when the server refuses, and says why', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Indisponible.' }));
            await boot();

            document.getElementById('passage-optimize-run').click();

            await vi.waitFor(() => expect(feedback().textContent).toBe('Indisponible.'));
            expect(window.location.reload).not.toHaveBeenCalled();
        });

        it('ASKS BEFORE RESETTING, through the site dialog and never window.confirm', async () => {
            await boot();

            document.getElementById('passage-reset').click();

            await vi.waitFor(() => expect(window.ScoutMagicConfirm.ask).toHaveBeenCalled());
            expect(window.ScoutMagicConfirm.ask.mock.calls[0][0].message).toBe('Réinitialiser ?');
            await vi.waitFor(() => expect(lastRequest().url).toBe('/passage/reinitialiser'));
        });

        it('resets nothing when the question is answered no', async () => {
            window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(false)) };
            await boot();

            document.getElementById('passage-reset').click();

            await vi.waitFor(() => expect(window.ScoutMagicConfirm.ask).toHaveBeenCalled());
            expect(fetch).not.toHaveBeenCalled();
        });
    });

    describe('the planning block (IT-17)', () => {
        const wishSelect = () => document.querySelector('.passage-wish-select');
        const note = () => document.querySelector('.passage-note');
        const aiBox = () => document.querySelector('.passage-ai-suggestion');
        const aiCheckbox = () => document.querySelector('.passage-ai-confirm');

        it('saves the staff wish on change, under its own field name', async () => {
            await boot();

            wishSelect().value = '9';
            wishSelect().dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(lastRequest()).toEqual({
                url: '/passage/membre/77/souhait',
                body: { preferred_section_id: 9, _csrf_token: 'tok-123' },
            });
            await vi.waitFor(() => toasted('Enregistré.', 'success'));
        });

        it('puts the staff wish back, and says why, when the server refuses it', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Section inconnue.' }));
            await boot();

            wishSelect().value = '0';
            wishSelect().dispatchEvent(new Event('change'));

            await vi.waitFor(() => toasted('Section inconnue.', 'error'));
            expect(wishSelect().value).toBe('9');
        });

        it('saves the internal note on blur, and only on blur', async () => {
            await boot();

            note().value = 'À placer avec son frère.';
            note().dispatchEvent(new Event('input'));
            expect(fetch).not.toHaveBeenCalled();

            note().dispatchEvent(new Event('blur'));
            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(lastRequest()).toEqual({
                url: '/passage/membre/77/note',
                body: { note: 'À placer avec son frère.', _csrf_token: 'tok-123' },
            });
            await vi.waitFor(() => toasted('Enregistré.', 'success'));
        });

        it('sends nothing and says nothing for a note left as it was', async () => {
            await boot();
            note().dispatchEvent(new Event('blur'));
            await new Promise((resolve) => setTimeout(resolve, 0));
            expect(fetch).not.toHaveBeenCalled();
            expect(window.ScoutMagicToast.show).not.toHaveBeenCalled();
        });

        it('disables the staff wish while its save is in flight', async () => {
            let answer;
            global.fetch = vi.fn(() => new Promise((resolve) => { answer = resolve; }));
            await boot();

            wishSelect().value = '0';
            wishSelect().dispatchEvent(new Event('change'));
            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(wishSelect().disabled).toBe(true);

            answer({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) });
            await vi.waitFor(() => expect(wishSelect().disabled).toBe(false));
        });

        it('keeps a refused note on screen, so nothing the chief wrote is lost', async () => {
            global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
            await boot();

            note().value = 'Texte neuf.';
            note().dispatchEvent(new Event('blur'));

            await vi.waitFor(() => toasted('Erreur réseau.', 'error'));
            expect(note().value).toBe('Texte neuf.');
        });

        it('records a confirmation of the AI reading, and shows it', async () => {
            await boot();

            aiCheckbox().checked = true;
            aiCheckbox().dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(lastRequest().body.confirmed).toBe(true);
            expect(lastRequest().body.reading).toBe('h1');
            await vi.waitFor(() => expect(aiBox().classList.contains('alert-success')).toBe(true));
            toasted('Confirmé.', 'success');
        });

        it('says so when a confirmation is withdrawn', async () => {
            await boot();
            aiCheckbox().checked = false;
            aiCheckbox().dispatchEvent(new Event('change'));

            await vi.waitFor(() => toasted('Confirmation retirée.', 'success'));
            expect(aiBox().classList.contains('alert-warning')).toBe(true);
        });

        it('PUTS THE CONFIRMATION BACK when the server refuses it', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Non.' }));
            await boot();

            aiCheckbox().checked = true;
            aiCheckbox().dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(aiCheckbox().checked).toBe(false));
            expect(aiBox().classList.contains('alert-warning')).toBe(true);
            toasted('Non.', 'error');
        });

        it('attaches an ambiguous name to the member the chief picked', async () => {
            await boot();

            const picker = document.querySelector('.passage-friend-select');
            picker.value = '32';
            document.querySelector('.passage-friend-save').click();

            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(lastRequest()).toEqual({
                url: '/passage/souhait/5/rattacher',
                body: { matched_member_id: 32, _csrf_token: 'tok-123' },
            });
        });

        it('says so when a resolution is refused, beside the name it is about', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Pas un candidat.' }));
            await boot();

            document.querySelector('.passage-friend-save').click();

            await vi.waitFor(() =>
                expect(document.querySelector('.passage-friend-feedback').textContent).toBe('Pas un candidat.'));
            // An explicit button answers beside itself, never with a toast.
            expect(window.ScoutMagicToast.show).not.toHaveBeenCalled();
        });

        it('confirms a resolution beside the name it is about', async () => {
            await boot();

            document.querySelector('.passage-friend-save').click();

            await vi.waitFor(() =>
                expect(document.querySelector('.passage-friend-feedback').textContent).toBe('Enregistré.'));
        });
    });
});
