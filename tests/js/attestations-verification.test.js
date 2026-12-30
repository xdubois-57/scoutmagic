// Isolated JavaScript unit test — jsdom DOM only. Exercises the REAL
// public/assets/js/attestations-verification.js (imported below, never
// reimplemented): the file is an IIFE that installs
// window.ScoutMagicAttestationsVerification at import time.
//
// What is covered here is the class of bug that publishes a batch nobody
// can audit afterwards. A certificate is readable by its family and by
// nobody else once it is out (files.owner_member_id), so a row silently
// dropped by the filter, or a bulk command that touched more rows than its
// label claimed, is a family that never gets their document and nothing
// anywhere reporting it.
import { beforeEach, describe, expect, it, vi } from 'vitest';

async function loadVerification() {
    vi.resetModules();
    await import('../../public/assets/js/attestations-verification.js');
    return window.ScoutMagicAttestationsVerification;
}

/**
 * One row per entry: [id, function, alwaysVisible, checked, disabled].
 */
function renderRows(rows) {
    document.body.innerHTML = `
        <div id="attestations-function-filter" class="select-bar" data-mode="multi"></div>
        <p id="attestations-visible-count" data-total="${rows.length}"></p>
        <button type="button" id="attestations-toggle-visible"
                data-select-label="Sélectionner les {n} lignes affichées"
                data-select-one-label="Sélectionner la ligne affichée"
                data-select-part-label="Sélectionner {n} des {m} lignes affichées"
                data-deselect-label="Désélectionner les {n} lignes affichées"
                data-deselect-one-label="Désélectionner la ligne affichée"
                data-deselect-part-label="Désélectionner {n} des {m} lignes affichées"
                data-none-label="Aucune ligne affichée à sélectionner"></button>
        <div id="attestations-lines">
            ${rows.map(([id, fn, always, checked, disabled]) => `
                <div class="attestations-line" data-line-id="${id}"
                     data-function="${fn}" data-always-visible="${always}">
                    <input type="checkbox" class="attestations-line-check" name="line_ids[]"
                           value="${id}" ${checked ? 'checked' : ''} ${disabled ? 'disabled' : ''}>
                </div>`).join('')}
        </div>
        <div id="attestations-selected-count"></div>`;
}

/** The shape the deposit screen produces: two Scouts, one animateur, one unresolved. */
function renderStandardBatch() {
    renderRows([
        [1, 'Scout', 0, true, false],
        [2, 'Scout', 0, true, false],
        [3, "Animateur d'unité", 0, true, false],
        [4, '', 1, false, true],
    ]);
}

beforeEach(() => {
    document.body.innerHTML = '';
});

describe('filtering', () => {
    it('hides rows instead of removing them, so a filtered row keeps its state', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));

        // Untick the animateur, then filter on Scout — the classic sequence
        // that silently erased the decision when the filter removed nodes.
        rows[2].querySelector('input').checked = false;
        api.applyFilter(rows, ['Scout']);

        expect(document.querySelectorAll('.attestations-line').length).toBe(4);
        expect(rows[2].classList.contains('d-none')).toBe(true);
        expect(rows[2].querySelector('input').checked).toBe(false);

        // And it comes back, still unticked, when the filter is cleared.
        api.applyFilter(rows, []);
        expect(rows[2].classList.contains('d-none')).toBe(false);
        expect(rows[2].querySelector('input').checked).toBe(false);
    });

    it('shows every row when nothing is filtered', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));

        expect(api.applyFilter(rows, [])).toBe(4);
    });

    it('never hides a row that still needs somebody to decide something', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));

        // A row with no member has no function, so any filter would take it
        // away — and it is exactly the row somebody has to deal with.
        api.applyFilter(rows, ['Scout']);
        expect(rows[3].classList.contains('d-none')).toBe(false);

        api.applyFilter(rows, ["Animateur d'unité"]);
        expect(rows[3].classList.contains('d-none')).toBe(false);
    });

    it('filters on several functions at once', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));

        expect(api.applyFilter(rows, ['Scout', "Animateur d'unité"])).toBe(4);
    });
});

describe('the bulk command', () => {
    it('names the number of rows it will touch, not the size of the batch', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        const button = document.getElementById('attestations-toggle-visible');

        api.applyFilter(rows, ['Scout']);
        api.refreshToggleLabel(button, rows);

        // Two Scouts are tickable and shown; the unresolved row is shown but
        // not tickable, and the animateur is hidden.
        expect(button.textContent).toBe('Désélectionner 2 des 3 lignes affichées');
    });

    it('acts only on the rows that are shown', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));

        api.applyFilter(rows, ['Scout']);
        api.toggleVisible(rows);

        expect(rows[0].querySelector('input').checked).toBe(false);
        expect(rows[1].querySelector('input').checked).toBe(false);
        // Hidden, and therefore untouched — the whole point.
        expect(rows[2].querySelector('input').checked).toBe(true);
    });

    it('leaves a row in doubt alone while a filter is on, and takes it otherwise', async () => {
        const api = await loadVerification();
        renderRows([
            [1, 'Scout', 0, false, false],
            [2, '', 1, false, false],
        ]);
        const rows = api.rowsOf(document.getElementById('attestations-lines'));

        api.applyFilter(rows, ['Scout']);
        api.toggleVisible(rows);
        expect(rows[1].classList.contains('d-none')).toBe(false);
        expect(rows.map((row) => row.querySelector('input').checked)).toEqual([true, false]);

        api.applyFilter(rows, []);
        api.toggleVisible(rows);
        expect(rows.map((row) => row.querySelector('input').checked)).toEqual([true, true]);
    });

    it('is not moved by filtering alone', async () => {
        const api = await loadVerification();
        renderRows([
            [1, 'Scout', 0, true, false],
            [2, "Animateur d'unité", 0, false, false],
        ]);
        const rows = api.rowsOf(document.getElementById('attestations-lines'));

        api.applyFilter(rows, ["Animateur d'unité"]);
        api.applyFilter(rows, []);

        expect(rows.map((row) => row.querySelector('input').checked)).toEqual([true, false]);
    });

    it('offers to select when the shown rows are not all ticked', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        const button = document.getElementById('attestations-toggle-visible');

        rows[0].querySelector('input').checked = false;
        api.refreshToggleLabel(button, rows);

        expect(button.textContent).toBe('Sélectionner 3 des 4 lignes affichées');
    });

    it('never ticks a row that has no destination', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));

        api.toggleVisible(rows);
        api.toggleVisible(rows);

        expect(rows[3].querySelector('input').checked).toBe(false);
    });

    it('is disabled when the filter leaves nothing tickable on screen', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        const button = document.getElementById('attestations-toggle-visible');

        api.applyFilter(rows, ['Fonction que personne ne porte']);
        api.refreshToggleLabel(button, rows);

        expect(button.hasAttribute('disabled')).toBe(true);
        expect(button.textContent).toBe('Aucune ligne affichée à sélectionner');
    });
});

describe('a row held back for a check', () => {
    function heldBackBatch() {
        renderRows([
            [1, 'Scout', 0, true, false],
            [2, 'Scout', 1, false, false],
        ]);
        document.querySelector('[data-line-id="2"]').dataset.needsCheck = '1';
    }

    it('is ticked by the bulk command with the others, and unticked with them', async () => {
        const api = await loadVerification();
        heldBackBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        const button = document.getElementById('attestations-toggle-visible');
        const ticks = () => rows.map((row) => row.querySelector('input').checked);

        api.refreshToggleLabel(button, rows);
        expect(button.textContent).toBe('Sélectionner les 2 lignes affichées');

        api.toggleVisible(rows);
        expect(ticks()).toEqual([true, true]);

        api.toggleVisible(rows);
        expect(ticks()).toEqual([false, false]);
    });

    it('of another function than the filter\'s stays shown and is left alone', async () => {
        const api = await loadVerification();
        renderRows([
            [1, 'Scout', 0, false, false],
            [2, "Animateur d'unité", 1, false, false],
        ]);
        document.querySelector('[data-line-id="2"]').dataset.needsCheck = '1';
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        const button = document.getElementById('attestations-toggle-visible');

        api.applyFilter(rows, ['Scout']);
        api.refreshToggleLabel(button, rows);
        expect(button.textContent).toBe('Sélectionner 1 des 2 lignes affichées');

        api.toggleVisible(rows);
        expect(rows.map((row) => row.querySelector('input').checked)).toEqual([true, false]);
    });

    it('stays « à traiter » until somebody ticks it', async () => {
        heldBackBatch();
        document.body.insertAdjacentHTML('beforeend', '<div id="attestations-pending-count"></div>');
        await loadVerification();
        const pending = document.getElementById('attestations-pending-count');
        const box = document.querySelector('[data-line-id="2"] input');

        document.dispatchEvent(new Event('DOMContentLoaded'));
        expect(pending.textContent).toBe('1');

        box.checked = true;
        box.dispatchEvent(new Event('change', { bubbles: true }));
        expect(pending.textContent).toBe('0');
    });

    it('once ticked by hand, is unticked with the others', async () => {
        const api = await loadVerification();
        heldBackBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        rows[1].querySelector('input').checked = true;

        api.toggleVisible(rows);

        expect(rows[0].querySelector('input').checked).toBe(false);
        expect(rows[1].querySelector('input').checked).toBe(false);
    });
});

describe('the two counters', () => {
    it('answers two different questions, and only one of them decides', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        const visible = document.getElementById('attestations-visible-count');
        const selected = document.getElementById('attestations-selected-count');

        api.applyFilter(rows, ['Scout']);
        api.refreshCounters(rows, visible, selected);

        // Three on screen (two Scouts plus the unresolved row)…
        expect(visible.textContent).toBe('3 affichées sur 4');
        // …and three still going out, because filtering changes nothing
        // about what the batch will hold.
        expect(selected.textContent).toBe('3');
    });

    it('follows the ticks rather than the filter', async () => {
        const api = await loadVerification();
        renderStandardBatch();
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        const selected = document.getElementById('attestations-selected-count');

        rows[0].querySelector('input').checked = false;
        api.refreshCounters(rows, null, selected);

        expect(selected.textContent).toBe('2');
    });

    it('agrees in number and gender when one row is shown', async () => {
        const api = await loadVerification();
        renderRows([[1, 'Scout', 0, true, false]]);
        const rows = api.rowsOf(document.getElementById('attestations-lines'));
        const visible = document.getElementById('attestations-visible-count');

        api.refreshCounters(rows, visible, null);

        expect(visible.textContent).toBe('1 affichée sur 1');
    });
});

describe('wiring', () => {
    it('re-filters and recounts when the select bar announces a change', async () => {
        await loadVerification();
        renderStandardBatch();

        // The script binds on import; re-import it now that the DOM exists.
        vi.resetModules();
        await import('../../public/assets/js/attestations-verification.js');

        document.getElementById('attestations-function-filter').dispatchEvent(
            new CustomEvent('select-bar:change', { detail: { selectedIds: ['Scout'] } })
        );

        const rows = document.querySelectorAll('.attestations-line');
        expect(rows[2].classList.contains('d-none')).toBe(true);
        expect(document.getElementById('attestations-visible-count').textContent)
            .toBe('3 affichées sur 4');
    });

    it('recounts when a checkbox is ticked', async () => {
        await loadVerification();
        renderStandardBatch();
        vi.resetModules();
        await import('../../public/assets/js/attestations-verification.js');

        const box = document.querySelector('.attestations-line-check');
        box.checked = false;
        box.dispatchEvent(new Event('change', { bubbles: true }));

        expect(document.getElementById('attestations-selected-count').textContent).toBe('2');
    });
});

/** The whole screen as the batch page draws it, wired. */
async function openScreen(rows, heldBack = []) {
    renderRows(rows);
    heldBack.forEach((id) => {
        document.querySelector(`[data-line-id="${id}"]`).dataset.needsCheck = '1';
    });
    document.body.insertAdjacentHTML('beforeend', `
        <div id="attestations-pending-count"></div>
        <button type="submit" id="attestations-publish">Publier
            <span id="attestations-publish-count"></span>
            <span id="attestations-publish-noun" data-one="attestation" data-many="attestations"></span>
        </button>`);
    await loadVerification();

    const text = (id) => document.getElementById(id).textContent.replace(/\s+/g, ' ').trim();
    return {
        text,
        toggle: document.getElementById('attestations-toggle-visible'),
        publish: document.getElementById('attestations-publish'),
        boxes: [...document.querySelectorAll('.attestations-line-check')],
        tick(index, checked = true) {
            this.boxes[index].checked = checked;
            this.boxes[index].dispatchEvent(new Event('change', { bubbles: true }));
        },
        filter(selectedIds) {
            document.getElementById('attestations-function-filter').dispatchEvent(
                new CustomEvent('select-bar:change', { detail: { selectedIds } })
            );
        },
    };
}

describe('the batch of issue #2157', () => {
    it('127 rows to check: one click ticks them all, a second unticks them', async () => {
        const ids = Array.from({ length: 127 }, (_, i) => i + 1);
        const screen = await openScreen(ids.map((id) => [id, 'Scout', 1, false, false]), ids);

        // Nothing is ticked in advance, and nothing can be published yet.
        expect(screen.boxes.some((box) => box.checked)).toBe(false);
        expect(screen.text('attestations-toggle-visible')).toBe('Sélectionner les 127 lignes affichées');
        expect(screen.toggle.disabled).toBe(false);
        expect(screen.text('attestations-publish')).toBe('Publier 0 attestation');
        expect(screen.publish.disabled).toBe(true);
        expect(screen.text('attestations-pending-count')).toBe('127');

        screen.toggle.click();
        expect(screen.boxes.every((box) => box.checked)).toBe(true);
        expect(screen.text('attestations-toggle-visible')).toBe('Désélectionner les 127 lignes affichées');
        expect(screen.text('attestations-selected-count')).toBe('127');
        expect(screen.text('attestations-publish')).toBe('Publier 127 attestations');
        expect(screen.publish.disabled).toBe(false);
        expect(screen.text('attestations-pending-count')).toBe('0');

        screen.toggle.click();
        expect(screen.boxes.some((box) => box.checked)).toBe(false);
        expect(screen.text('attestations-publish')).toBe('Publier 0 attestation');
        expect(screen.publish.disabled).toBe(true);
    });

    it('counts a row ticked by hand despite its warning, hidden by the filter or not', async () => {
        const screen = await openScreen([
            [1, 'Scout', 1, false, false],
            [2, 'Scout', 0, false, false],
            [3, "Animateur d'unité", 0, false, false],
        ], [1]);

        screen.tick(0);
        expect(screen.text('attestations-publish')).toBe('Publier 1 attestation');
        screen.tick(2);
        expect(screen.text('attestations-publish')).toBe('Publier 2 attestations');

        screen.filter(['Scout']);
        expect(screen.text('attestations-selected-count')).toBe('2');
        expect(screen.text('attestations-publish')).toBe('Publier 2 attestations');

        // The command touches the filtered rows; the hidden one keeps its tick.
        screen.toggle.click();
        screen.toggle.click();
        expect(screen.boxes.map((box) => box.checked)).toEqual([false, false, true]);
        expect(screen.text('attestations-publish')).toBe('Publier 1 attestation');

        // What the form would send is what the button says.
        expect(screen.boxes.filter((box) => box.checked && !box.disabled)).toHaveLength(1);
    });

    it('tells the rows it can tick from those it shows, and one row from several', async () => {
        const mixed = await openScreen([[1, 'Scout', 0, false, false], [2, '', 1, false, true]]);
        expect(mixed.text('attestations-toggle-visible')).toBe('Sélectionner 1 des 2 lignes affichées');
        mixed.toggle.click();
        expect(mixed.text('attestations-toggle-visible')).toBe('Désélectionner 1 des 2 lignes affichées');
        expect(mixed.boxes[1].checked).toBe(false);

        const single = await openScreen([[1, 'Scout', 0, false, false]]);
        expect(single.text('attestations-toggle-visible')).toBe('Sélectionner la ligne affichée');
        single.toggle.click();
        expect(single.text('attestations-toggle-visible')).toBe('Désélectionner la ligne affichée');

        const none = await openScreen([[1, '', 1, false, true]]);
        expect(none.text('attestations-toggle-visible')).toBe('Aucune ligne affichée à sélectionner');
        expect(none.toggle.disabled).toBe(true);
    });

    it('counts again when the browser puts the ticks back', async () => {
        const screen = await openScreen([[1, 'Scout', 0, false, false]]);

        screen.boxes[0].checked = true;
        globalThis.dispatchEvent(new Event('pageshow'));

        expect(screen.text('attestations-publish')).toBe('Publier 1 attestation');
        expect(screen.publish.disabled).toBe(false);
    });
});

describe('the publish button', () => {
    it('carries the number of ticked rows, and follows each tick', async () => {
        renderRows([
            [1, 'Scout', 0, true, false],
            [2, "Animateur d'unité", 0, false, false],
        ]);
        document.body.insertAdjacentHTML('beforeend', '<span id="attestations-publish-count">9</span>');
        await loadVerification();
        const publish = document.getElementById('attestations-publish-count');
        expect(publish.textContent).toBe('1');

        const box = document.querySelectorAll('.attestations-line-check')[1];
        box.checked = true;
        box.dispatchEvent(new Event('change', { bubbles: true }));

        expect(publish.textContent).toBe('2');
        expect(document.getElementById('attestations-selected-count').textContent).toBe('2');
    });
});
