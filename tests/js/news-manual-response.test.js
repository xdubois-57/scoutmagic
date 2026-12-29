// Isolated JavaScript unit test — jsdom only, no PHP server, no network.
// Exercises the REAL public/assets/js/news-manual-response.js with the real
// api.js: the « Ajouter une réponse » dialog of a form's responses page
// (issue #2201). The markup mirrors modules/news/views/partials/
// _manual_response.html.twig; Tests\Modules\News\Controller\
// ManualResponseOnMysqlTest pins what the server renders and answers.
import { beforeEach, describe, expect, it, vi } from 'vitest';

const FIELDS = `
    <input type="hidden" name="token" value="${'a'.repeat(32)}">
    <input type="email" name="contact_email" value="famille@example.test">
    <div data-manual-ready>
        <div class="mb-3">
            <input type="number" class="news-number-field" name="field_7" data-price="12.5" value="2">
        </div>
        <div class="mb-3">
            <input type="checkbox" name="field_8[]" value="Végétarien" checked>
            <input type="checkbox" name="field_8[]" value="Sans porc" checked>
        </div>
        <div data-manual-payment hidden>
            <span data-manual-total></span>
            <input type="radio" name="communication_mode" id="manual-response-generate" value="generate" checked>
            <input type="radio" name="communication_mode" id="manual-response-own" value="own">
            <div data-manual-own hidden>
                <input type="text" id="manual-response-communication" name="communication">
                <button type="button" data-manual-check>Vérifier</button>
                <div data-manual-state></div>
            </div>
        </div>
    </div>`;

const FREE = {
    success: true,
    status: 'free',
    communication: '+++123/4567/89002+++',
    message: 'Communication valide et libre.',
    history_complete: true,
    fingerprint: 'f1',
    movements: [
        { id: 3, date: '2 mai 2024', amount: '10,00 €', account: 'Unité', state: 'Non imputé', attachable: true, available_cents: 1000 },
        { id: 4, date: '3 mai 2024', amount: '25,00 €', account: '<b>Camps</b>', state: 'Autre compte', attachable: false, available_cents: 0 },
    ],
};

/** @type {{url: string, body: any}[]} */
let calls;
/** @type {Record<string, any>} */
let answers;

const $ = (selector) => document.querySelector(selector);
const save = () => $('[data-manual-save]');
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
const type = (selector, value) => {
    $(selector).value = value;
    $(selector).dispatchEvent(new Event('input', { bubbles: true }));
};
const choose = (selector) => {
    $(selector).checked = !$(selector).checked || $(selector).type === 'radio';
    $(selector).dispatchEvent(new Event('input', { bubbles: true }));
    $(selector).dispatchEvent(new Event('change', { bubbles: true }));
};
const submit = async () => {
    $('#manual-response-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await settle();
    await settle();
};
const verify = async (value = '123 4567 89002') => {
    choose('#manual-response-own');
    type('#manual-response-communication', value);
    $('[data-manual-check]').click();
    await settle();
};

async function open() {
    document.body.innerHTML = `
        <meta name="csrf-token" content="t">
        <div class="modal" id="manual-response">
            <div data-manual-error hidden></div>
            <form id="manual-response-form" data-manual-response="/news/5/form/responses/manual"></form>
            <button data-manual-save disabled></button>
        </div>`;
    vi.resetModules();
    await import('../../public/assets/js/api.js');
    await import('../../public/assets/js/news-manual-response.js');
    $('#manual-response').dispatchEvent(new Event('show.bs.modal'));
    await settle();
}

beforeEach(async () => {
    calls = [];
    answers = { fields: FIELDS, check: FREE, save: { success: false, error: 'Refusé.' } };
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const body = options?.body ? JSON.parse(options.body) : null;
        calls.push({ url: String(url), body });
        const kind = url.includes('/fields') ? 'fields' : url.endsWith('/communication') ? 'check' : 'save';
        const answer = typeof answers[kind] === 'function' ? await answers[kind](body) : answers[kind];
        if (answer === null) {
            throw new TypeError('network');
        }
        const ok = kind === 'fields' || answer.success;
        return { ok, status: ok ? 200 : 422, text: async () => answer, json: async () => answer };
    }));
    await open();
});

describe('opening', () => {
    it('asks for its content and shows the total', () => {
        expect(calls[0].url).toBe('/news/5/form/responses/manual/fields');
        expect($('[data-manual-payment]').hidden).toBe(false);
        expect($('[data-manual-total]').textContent).toBe('25,00 €');
        expect(save().disabled).toBe(false);
    });

    it('has no payment block when there is nothing to pay', () => {
        type('[name="field_7"]', '0');
        expect($('[data-manual-payment]').hidden).toBe(true);
    });

    it('reads the fields again for the account chosen, and drops them when it is un-chosen', async () => {
        const picked = (selected) => $('#manual-response-form').dispatchEvent(
            new CustomEvent('search-picker:change', { detail: { selected } })
        );
        picked([{ id: 12, label: 'Camille' }]);
        await settle();
        expect(calls.at(-1).url).toBe('/news/5/form/responses/manual/fields?account_id=12');
        picked([]);
        expect($('[name="field_7"]')).toBeNull();
        expect(save().disabled).toBe(true);
    });

    it('keeps one token for each account until it is opened again', async () => {
        let number = 0;
        answers.fields = () => FIELDS.replace('a'.repeat(32), `token-${++number}`);
        await open();
        const pick = async (id) => {
            $('#manual-response-form').dispatchEvent(
                new CustomEvent('search-picker:change', { detail: { selected: [{ id, label: 'x' }] } })
            );
            await settle();
            return $('[name="token"]').value;
        };
        const first = await pick(12);
        expect(await pick(13)).not.toBe(first);
        expect(await pick(12)).toBe(first);
        $('#manual-response').dispatchEvent(new Event('show.bs.modal'));
        await settle();
        expect(await pick(12)).not.toBe(first);
    });

    it('drops the fields still on their way when the account is un-chosen', async () => {
        let answer;
        answers.fields = () => new Promise((resolve) => { answer = resolve; });
        const picked = (selected) => $('#manual-response-form').dispatchEvent(
            new CustomEvent('search-picker:change', { detail: { selected } })
        );
        picked([{ id: 12, label: 'Camille' }]);
        await settle();
        picked([]);
        answer(FIELDS);
        await settle();
        expect($('[name="field_7"]')).toBeNull();
    });

    it('says when it could not be prepared', async () => {
        answers.fields = null;
        await open();
        expect($('[data-manual-error]').hidden).toBe(false);
        expect(save().disabled).toBe(true);
    });
});

describe('a communication the family has', () => {
    it('cannot be saved before it was checked', async () => {
        choose('#manual-response-own');
        expect(save().disabled).toBe(true);
        await verify();
        expect(calls.at(-1).body.communication).toBe('123 4567 89002');
        expect(save().disabled).toBe(false);
    });

    it('ticks what can pay, shows the rest unticked, and writes it as text', async () => {
        await verify();
        const boxes = document.querySelectorAll('[data-manual-movement]');
        expect([...boxes].map((box) => [box.checked, box.disabled])).toEqual([[true, false], [false, true]]);
        expect($('[data-manual-state] b')).toBeNull();
        expect($('[data-manual-state]').textContent).toContain('<b>Camps</b>');
        expect($('[data-manual-summary]').textContent).toBe('10,00 € rattachés sur 25,00 € dus : il restera 15,00 € à payer.');
        choose('[data-manual-movement]');
        expect($('[data-manual-summary]').textContent).toContain('0,00 € rattachés');
    });

    it('is checked on leaving the field, once', async () => {
        choose('#manual-response-own');
        type('#manual-response-communication', '123');
        $('#manual-response-communication').dispatchEvent(new Event('change', { bubbles: true }));
        await settle();
        $('[data-manual-check]').click();
        await settle();
        expect(calls.filter((call) => call.url.endsWith('/communication'))).toHaveLength(1);
    });

    it('is forgotten as soon as it is typed over, even by an answer on its way', async () => {
        let answer;
        answers.check = () => new Promise((resolve) => { answer = resolve; });
        await verify();
        type('#manual-response-communication', '999');
        answer(FREE);
        await settle();
        expect($('[data-manual-state]').textContent).toBe('');
        expect(save().disabled).toBe(true);
    });

    it('refuses to save one that is taken, and says when the history is unfinished', async () => {
        answers.check = { ...FREE, status: 'taken', message: 'Déjà attribuée.', movements: [] };
        await verify();
        expect($('[data-manual-state]').textContent).toBe('Déjà attribuée.');
        expect(save().disabled).toBe(true);
        answers.check = { ...FREE, history_complete: false };
        await verify('1');
        expect($('[data-manual-state]').textContent).toContain('peut-être incomplète');
    });
});

describe('saving', () => {
    it('sends the answers, the choice made and the list it was made on', async () => {
        await verify();
        await submit();
        const sent = calls.at(-1).body;
        expect(sent).toMatchObject({
            token: 'a'.repeat(32),
            field_7: '2',
            field_8: ['Végétarien', 'Sans porc'],
            communication_mode: 'own',
            attach: [3],
            fingerprint: 'f1',
        });
    });

    it('keeps everything on a refusal, and shows it by the field', async () => {
        answers.save = { success: false, error: 'Trop long.', field_id: 7 };
        await submit();
        expect($('[data-manual-error]').textContent).toBe('Trop long.');
        expect($('[name="field_7"]').classList.contains('is-invalid')).toBe(true);
        expect($('[name="field_7"]').value).toBe('2');
        expect(save().disabled).toBe(false);
        await submit();
        expect(document.querySelectorAll('[data-manual-field-error]')).toHaveLength(1);
        expect(calls.at(-1).body.token).toBe('a'.repeat(32));
    });

    it('checks again when the movements have changed', async () => {
        await verify();
        answers.save = { success: false, error: 'La liste a changé.', recheck: true };
        answers.check = { ...FREE, fingerprint: 'f2', movements: [] };
        await submit();
        await settle();
        expect(calls.at(-1).url).toMatch(/\/communication$/);
        expect($('[data-manual-error]').textContent).toBe('La liste a changé.');
        expect(document.querySelectorAll('[data-manual-movement]')).toHaveLength(0);
        expect(save().disabled).toBe(false);
    });

    it('sends once for a double click, and can retry after a lost connection', async () => {
        let answer;
        answers.save = () => new Promise((resolve) => { answer = resolve; });
        await submit();
        type('[name="field_7"]', '3');
        expect(save().disabled).toBe(true);
        await submit();
        expect(calls.filter((call) => call.url.endsWith('/manual'))).toHaveLength(1);
        answer(null);
        await settle();
        await settle();
        expect($('[data-manual-error]').textContent).toContain('ne le sera pas deux fois');
        expect(save().disabled).toBe(false);
    });
});
