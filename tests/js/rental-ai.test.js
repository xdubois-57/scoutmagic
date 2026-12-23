// Isolated JavaScript unit test — jsdom only, no PHP server, no network.
// Exercises the REAL public/assets/js/rental-ai.js (#1836): the AI helpers of
// a booking's managers. The model only proposes — nothing here is saved.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '../../public/assets/js/ai-button.js';
import { parseIndex, placeDraft, proposeReading, readMeter, runDraft, runMissing, runSummary, sameIndex, wire }
    from '../../public/assets/js/rental-ai.js';

const NOTHING = "Pas de proposition de l'IA.";
const NOT_CHECKED = "L'IA n'a pas pu répondre : rien n'a été vérifié.";
const NONE = 'Aucune précision supplémentaire identifiée.';

function page() {
    document.body.innerHTML = `
        <div hidden data-rental-ai data-ai-meter-url="/ia/compteur"
             data-ai-missing-url="/ia/manquant" data-ai-summary-url="/ia/resume"></div>
        <form data-ai-meter>
            <div class="input-group">
                <input name="value" value="">
                <button type="button" data-ai-meter-read disabled><i class="bi bi-magic"></i></button>
            </div>
            <div data-ai-meter-note></div>
            <div data-photo-tile></div>
        </form>
        <div data-ai-card="missing">
            <button type="button" data-ai-run="missing"><i class="bi bi-magic"></i></button>
            <p data-ai-wait>attente</p><ul data-ai-items hidden></ul><p data-ai-none hidden></p>
            <p data-ai-by hidden></p>
        </div>
        <div data-ai-card="summary">
            <button type="button" data-ai-run="summary"><i class="bi bi-magic"></i></button>
            <p data-ai-wait>attente</p><p data-ai-summary hidden></p><p data-ai-by hidden></p>
        </div>
        <form data-write-to-renter>
            <button type="button" data-ai-draft><i class="bi bi-magic"></i></button>
            <textarea name="body"></textarea><p data-ai-by hidden></p>
        </form>`;
    return document.querySelector('form[data-ai-meter]');
}

function reply(data) {
    globalThis.fetch = vi.fn(() => Promise.resolve({ json: () => Promise.resolve(data) }));
}

let toast;

beforeEach(() => {
    toast = vi.fn();
    window.ScoutMagicToast = { show: toast };
    window.ScoutMagicApi = {
        csrfToken: () => 'tok',
        postJson: vi.fn(() => Promise.resolve({ ok: true, status: 200, data: {} })),
    };
});

afterEach(() => {
    document.body.innerHTML = '';
});

describe('reading numbers', () => {
    it('compares readings however they are written', () => {
        expect(parseIndex('1 234,5')).toBe(1234.5);
        expect(parseIndex('abc')).toBeNull();
        expect(sameIndex('813,07', '813.070')).toBe(true);
        expect(sameIndex('813,07', '813,08')).toBe(false);
    });
});

describe('proposeReading — never over what is typed (D4)', () => {
    it('fills an empty field and marks it as proposed', () => {
        const form = page();
        proposeReading(form, '813,07');
        const field = form.querySelector('input[name="value"]');
        expect(field.value).toBe('813,07');
        expect(field.classList.contains('ai-proposed')).toBe(true);
        expect(form.querySelector('[data-ai-meter-note]').textContent).toContain('vérifiez');
    });

    it('keeps a different typed value and offers « Utiliser »', () => {
        const form = page();
        const field = form.querySelector('input[name="value"]');
        field.value = '800';
        proposeReading(form, '813,07');
        expect(field.value).toBe('800');
        const note = form.querySelector('[data-ai-meter-note]');
        expect(note.textContent).toContain('Lu sur la photo : 813,07');
        note.querySelector('[data-ai-use]').click();
        expect(field.value).toBe('813,07');
    });

    it('says nothing when the typed value is the same', () => {
        const form = page();
        form.querySelector('input[name="value"]').value = '813.07';
        proposeReading(form, '813,07');
        expect(form.querySelector('[data-ai-meter-note]').textContent).toBe('');
    });
});

describe('readMeter', () => {
    it('sends the photo only, with the CSRF token, and fills the field', async () => {
        wire(document);
        const form = page();
        reply({ success: true, value: '813,07' });
        const file = new File(['x'], 'p.jpg', { type: 'image/jpeg' });
        form.querySelector('[data-photo-tile]').dispatchEvent(new CustomEvent('photo-tile:changed', {
            bubbles: true, detail: { files: [file], added: [file] },
        }));
        await vi.waitFor(() => expect(form.querySelector('input[name="value"]').value).toBe('813,07'));
        const [url, init] = globalThis.fetch.mock.calls[0];
        expect(url).toBe('/ia/compteur');
        expect([...init.body.keys()].sort()).toEqual(['_csrf_token', 'photo']);
        expect(init.headers['X-CSRF-Token']).toBe('tok');
        expect(toast).not.toHaveBeenCalled();
    });

    it('enables the wand once a photo waits, without reading when none was added', async () => {
        wire(document);
        const form = page();
        reply({ success: true, value: '1' });
        const file = new File(['x'], 'p.jpg');
        form.querySelector('[data-photo-tile]').dispatchEvent(new CustomEvent('photo-tile:changed', {
            bubbles: true, detail: { files: [file], added: [] },
        }));
        expect(form.querySelector('[data-ai-meter-read]').disabled).toBe(false);
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('says « Pas de proposition » when the model offers nothing', async () => {
        const form = page();
        reply({ success: false });
        wire(document);
        const file = new File(['x'], 'p.jpg');
        form.querySelector('[data-photo-tile]').dispatchEvent(new CustomEvent('photo-tile:changed', {
            bubbles: true, detail: { files: [file], added: [file] },
        }));
        await vi.waitFor(() => expect(toast).toHaveBeenCalledWith(NOTHING, { variant: 'error' }));
        expect(form.querySelector('input[name="value"]').value).toBe('');
    });

    it('does nothing without a photo', async () => {
        const form = page();
        globalThis.fetch = vi.fn();
        await readMeter(form);
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('drops the highlight as soon as the manager edits the value', () => {
        wire(document);
        const form = page();
        proposeReading(form, '5');
        const field = form.querySelector('input[name="value"]');
        field.dispatchEvent(new Event('input', { bubbles: true }));
        expect(field.classList.contains('ai-proposed')).toBe(false);
    });
});

describe('a reading in flight', () => {
    function choose(form, file, added = [file]) {
        form.querySelector('[data-photo-tile]').dispatchEvent(new CustomEvent('photo-tile:changed', {
            bubbles: true, detail: { files: file ? [file] : [], added: file ? added : [] },
        }));
    }

    it('is not asked twice by a second click', async () => {
        wire(document);
        const form = page();
        let release;
        globalThis.fetch = vi.fn(() => new Promise((resolve) => {
            release = () => resolve({ json: () => Promise.resolve({ success: true, value: '5' }) });
        }));
        choose(form, new File(['x'], 'p.jpg'), []);
        form.querySelector('[data-ai-meter-read]').click();
        form.querySelector('[data-ai-meter-read]').click();
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        release();
        await vi.waitFor(() => expect(form.querySelector('input[name="value"]').value).toBe('5'));
    });

    it('is dropped when the photo goes away before the answer', async () => {
        wire(document);
        const form = page();
        let release;
        globalThis.fetch = vi.fn(() => new Promise((resolve) => {
            release = () => resolve({ json: () => Promise.resolve({ success: true, value: '5' }) });
        }));
        const file = new File(['x'], 'p.jpg');
        choose(form, file);
        choose(form, null);
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        release();
        await vi.waitFor(() => expect(form.querySelector('[data-ai-meter-read]').disabled).toBe(true));
        expect(form.querySelector('input[name="value"]').value).toBe('');
    });

    it('finds its wand ready again after a panel was re-rendered with a saved photo', () => {
        wire(document);
        const form = page();
        const wand = form.querySelector('[data-ai-meter-read]');
        wand.dataset.aiPhotoUrl = '/files/9';
        document.dispatchEvent(new CustomEvent('rental-booking:refreshed', { bubbles: true }));
        expect(wand.disabled).toBe(false);
    });
});

describe('the cards', () => {
    it('lists the missing points', async () => {
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({
            ok: true, status: 200, data: { success: true, items: ['Le nombre de nuits'], draft: 'Bonjour' },
        });
        const card = document.querySelector('[data-ai-card="missing"]');
        await runMissing(card, card.querySelector('[data-ai-run]'));
        expect(window.ScoutMagicApi.postJson).toHaveBeenCalledWith('/ia/manquant', {});
        expect(card.querySelector('[data-ai-items] li').textContent).toBe('Le nombre de nuits');
        expect(card.querySelector('[data-ai-by]').hidden).toBe(false);
    });

    it('says nothing was checked when the model could not answer, never that nothing is missing', async () => {
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({ ok: true, status: 200, data: { success: false } });
        const card = document.querySelector('[data-ai-card="missing"]');
        await runMissing(card, card.querySelector('[data-ai-run]'));
        expect(toast).toHaveBeenCalledWith(NOT_CHECKED, { variant: 'error' });
        expect(card.querySelector('[data-ai-items]').hidden).toBe(true);
        expect(card.querySelector('[data-ai-none]').hidden).toBe(true);
    });

    it('says plainly when nothing is left to ask, with the next step of the booking (#2002)', async () => {
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({
            ok: true,
            status: 200,
            data: {
                success: true, items: [], draft: '', none: true, message: NONE, next_step: "En attente de l'acompte.",
            },
        });
        const card = document.querySelector('[data-ai-card="missing"]');
        await runMissing(card, card.querySelector('[data-ai-run]'));
        const none = card.querySelector('[data-ai-none]');
        expect(none.hidden).toBe(false);
        expect(none.textContent).toBe(NONE + " En attente de l'acompte.");
        expect(card.querySelector('[data-ai-items]').hidden).toBe(true);
        expect(card.querySelector('[data-ai-by]').hidden).toBe(true);
        expect(card.querySelector('[data-ai-wait]').hidden).toBe(true);
        expect(toast).not.toHaveBeenCalled();
    });

    it('forgets the last conclusion when a retry fails', async () => {
        page();
        const card = document.querySelector('[data-ai-card="missing"]');
        window.ScoutMagicApi.postJson.mockResolvedValueOnce({
            ok: true, status: 200, data: { success: true, items: [], draft: '', none: true, message: NONE },
        });
        await runMissing(card, card.querySelector('[data-ai-run]'));
        expect(card.querySelector('[data-ai-none]').hidden).toBe(false);

        window.ScoutMagicApi.postJson.mockResolvedValueOnce({ ok: true, status: 200, data: { success: false } });
        await runMissing(card, card.querySelector('[data-ai-run]'));
        expect(card.querySelector('[data-ai-none]').hidden).toBe(true);
        expect(card.querySelector('[data-ai-none]').textContent).toBe('');
        expect(toast).toHaveBeenCalledWith(NOT_CHECKED, { variant: 'error' });
    });

    it('writes the next step with textContent, never as markup', async () => {
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({
            ok: true, status: 200, data: { success: true, items: [], none: true, message: NONE, next_step: '<b>x</b>' },
        });
        const card = document.querySelector('[data-ai-card="missing"]');
        await runMissing(card, card.querySelector('[data-ai-run]'));
        expect(card.querySelector('[data-ai-none] b')).toBeNull();
    });

    it('writes the summary with textContent, never as markup', async () => {
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({
            ok: true, status: 200, data: { success: true, summary: '<b>Résumé</b>' },
        });
        const card = document.querySelector('[data-ai-card="summary"]');
        await runSummary(card, card.querySelector('[data-ai-run]'));
        const target = card.querySelector('[data-ai-summary]');
        expect(target.textContent).toBe('<b>Résumé</b>');
        expect(target.querySelector('b')).toBeNull();
        expect(target.hidden).toBe(false);
    });
});

describe('the wand of « Écrire au locataire » (#1966, lot E)', () => {
    it('writes the draft into an empty field and says who wrote it', async () => {
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({
            ok: true, status: 200, data: { success: true, items: ['Un point'], draft: 'Bonjour,\n- Un point' },
        });
        const form = document.querySelector('form[data-write-to-renter]');
        await runDraft(form, form.querySelector('[data-ai-draft]'));
        expect(window.ScoutMagicApi.postJson).toHaveBeenCalledWith('/ia/manquant', {});
        expect(form.querySelector('textarea').value).toBe('Bonjour,\n- Un point');
        expect(form.querySelector('[data-ai-by]').hidden).toBe(false);
    });

    it('puts the draft under what is already typed, never over it', () => {
        page();
        const field = document.querySelector('textarea');
        field.value = 'Merci pour les photos.  \n';
        placeDraft(field, 'Bonjour');
        expect(field.value).toBe('Merci pour les photos.\n\nBonjour');
    });

    it('toasts and leaves the field alone when the model could not answer', async () => {
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({ ok: true, status: 200, data: { success: false } });
        const form = document.querySelector('form[data-write-to-renter]');
        form.querySelector('textarea').value = 'Déjà écrit';
        await runDraft(form, form.querySelector('[data-ai-draft]'));
        expect(toast).toHaveBeenCalledWith(NOT_CHECKED, { variant: 'error' });
        expect(form.querySelector('textarea').value).toBe('Déjà écrit');
    });

    it('writes no draft when nothing is left to ask, and says so (#2002)', async () => {
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({
            ok: true, status: 200, data: { success: true, items: [], draft: '', none: true, message: NONE },
        });
        const form = document.querySelector('form[data-write-to-renter]');
        await runDraft(form, form.querySelector('[data-ai-draft]'));
        expect(toast).toHaveBeenCalledWith(NONE, { variant: 'info' });
        expect(form.querySelector('textarea').value).toBe('');
        expect(form.querySelector('[data-ai-by]').hidden).toBe(true);
    });

    it('runs from a click on the wand once wired', async () => {
        wire(document);
        page();
        window.ScoutMagicApi.postJson.mockResolvedValue({
            ok: true, status: 200, data: { success: true, items: ['Un point'], draft: 'Bonjour' },
        });
        document.querySelector('[data-ai-draft]').click();
        await vi.waitFor(() => expect(document.querySelector('textarea').value).toBe('Bonjour'));
    });
});
