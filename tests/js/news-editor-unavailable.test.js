// Isolated JavaScript unit test — jsdom only. Exercises the REAL
// public/assets/js/news-form-builder.js and confirm.js (issue #1783).
//
// In Public and Lien direct nobody signs in to answer the form, so two
// choices cannot work: options drawn from « Membres liés au compte », and a
// limit of responses per person. They used to be `disabled` with the reason
// in a `title` — on a phone, an option that simply did nothing. Pinned here:
// they stay greyed out but answer with the dialog that says why, nothing is
// selected or changed by asking, they follow every change of visibility
// while a field panel is open, and a switch to Public names the fields
// already drawn from the members.
import { beforeEach, describe, expect, it, vi } from 'vitest';

const FIELDS = [
    { id: 1, field_type: 'text', label: 'Bloc de texte', is_required: false, options_source: null,
      options_manual: null, capacity_max: null, price_per_unit: null, confirmation_text: 'Bonjour' },
    { id: 2, field_type: 'checkbox', label: 'Enfants inscrits', is_required: true, options_source: 'members',
      options_manual: null, capacity_max: null, price_per_unit: null, confirmation_text: null },
    { id: 3, field_type: 'radio', label: 'Repas', is_required: true, options_source: 'manual',
      options_manual: 'Oui\nNon', capacity_max: null, price_per_unit: null, confirmation_text: null },
];

/**
 * @param {string} visibility
 * @param {Array<Object>} fields
 */
async function loadEditor(visibility, fields = FIELDS) {
    const radios = ['public', 'identified', 'chief', 'admin', 'direct_link']
        .map((v) => `<input type="radio" name="visibility" value="${v}" ${v === visibility ? 'checked' : ''}>`)
        .join('');
    document.body.innerHTML = `
        <form id="news-editor-form">
            <input type="hidden" id="fields_json_input" name="fields_json" value="">
            <input type="text" name="title" id="news-title" value="Un titre">
            <fieldset id="news-visibility-group">${radios}</fieldset>
            <div id="news-fields-list"></div>
            <button type="button" id="news-add-field-btn">Ajouter</button>
            <div id="news-field-type-picker" class="d-none"><div id="news-field-type-grid"></div>
                <button type="button" id="news-field-picker-close">Fermer</button></div>
            <div id="news-form-settings" class="d-none">
                <select id="form_response_limit" name="form_response_limit">
                    <option value="unlimited">Illimité</option>
                    <option value="one_per_account" selected>Une par compte</option>
                    <option value="one_per_member">Une par membre lié au compte</option>
                </select>
                <p id="news-access-public-help" class="d-none"></p>
                <output id="news-access-members-warning" class="d-none">Attention :
                    <span id="news-access-members-fields"></span>.</output>
            </div>
            <h2 id="news-form-box-heading">Article</h2>
            <div id="news-payment-settings" class="d-none"></div>
        </form>
        <script type="application/json" id="news-editor-data">${JSON.stringify({ fields })}</script>`;
    vi.resetModules();
    await import('../../public/assets/js/api.js?u=' + Math.random());
    await import('../../public/assets/js/toast.js?u=' + Math.random());
    await import('../../public/assets/js/confirm.js?u=' + Math.random());
    await import('../../public/assets/js/rich-text-link.js?u=' + Math.random());
    await import('../../public/assets/js/ai-button.js');
    await import('../../public/assets/js/news-form-builder.js?u=' + Math.random());
}

const dialog = () => document.getElementById('sm-confirm-modal');
const dialogTitle = () => document.getElementById('sm-confirm-modal-title')?.textContent;
const closeDialog = () => dialog()?.querySelector('.modal-footer button').click();
const limit = () => /** @type {HTMLSelectElement} */ (document.getElementById('form_response_limit'));

/** Opens the panel of the field whose row shows this label. */
function openField(label) {
    const row = [...document.querySelectorAll('#news-fields-list > div')]
        .find((r) => r.querySelector('.flex-grow-1').textContent.startsWith(label));
    row.firstElementChild.click();
}

const membersButton = () => [...document.querySelectorAll('[data-news-members-source]')][0];
const manualButton = () => membersButton().previousElementSibling;

function choose(value) {
    const radio = document.querySelector(`input[name="visibility"][value="${value}"]`);
    radio.checked = true;
    radio.dispatchEvent(new window.Event('change'));
}

beforeEach(() => {
    delete window.bootstrap;
});

describe('« Membres liés au compte » without a login', () => {
    it('is greyed out but reachable, and never natively disabled', async () => {
        await loadEditor('public');
        openField('Repas');

        expect(membersButton().disabled).toBe(false);
        expect(membersButton().getAttribute('aria-disabled')).toBe('true');
        expect(membersButton().classList.contains('news-option-unavailable')).toBe(true);
        expect(membersButton().hasAttribute('title')).toBe(false);
    });

    it('explains the restriction when activated, and selects nothing', async () => {
        await loadEditor('direct_link');
        openField('Repas');
        membersButton().click();

        expect(dialogTitle()).toBe('Connexion requise');
        expect(dialog().textContent).toContain('« Membres liés au compte » nécessite que les personnes');
        expect(dialog().textContent).toContain('« Membres connectés », « Animateurs » ou « Chefs d\'Unité »');
        expect(manualButton().className).toContain('btn-primary');
        expect(membersButton().className).toContain('btn-outline-primary');
        closeDialog();

        const serialized = () => {
            document.getElementById('news-editor-form').dispatchEvent(new window.Event('submit'));
            return JSON.parse(document.getElementById('fields_json_input').value);
        };
        expect(serialized().find((f) => f.label === 'Repas').options_source).toBe('manual');
        expect(document.querySelector('input[name="visibility"]:checked').value).toBe('direct_link');
    });

    it('becomes available at once when the visibility asks for a login, panel still open', async () => {
        await loadEditor('public');
        openField('Repas');
        choose('chief');

        expect(membersButton().hasAttribute('aria-disabled')).toBe(false);
        membersButton().click();
        expect(dialog()).toBeNull();
        expect(membersButton().className).toContain('btn-primary');

        choose('admin');
        choose('direct_link');
        expect(membersButton().getAttribute('aria-disabled')).toBe('true');
    });
});

describe('« Réponses par personne » without a login', () => {
    it('stays submitted as « Illimité », greyed out but not disabled', async () => {
        await loadEditor('public');

        expect(limit().disabled).toBe(false);
        expect(limit().getAttribute('aria-disabled')).toBe('true');
        expect(limit().value).toBe('unlimited');
    });

    it('explains instead of opening, by pointer or keyboard, and lets Tab through', async () => {
        await loadEditor('public');

        const press = new window.MouseEvent('mousedown', { bubbles: true, cancelable: true });
        limit().dispatchEvent(press);
        expect(press.defaultPrevented).toBe(true);
        expect(dialogTitle()).toBe('Connexion requise');
        expect(dialog().textContent).toContain('Limiter les réponses par personne');
        closeDialog();

        const arrow = new window.KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true });
        limit().dispatchEvent(arrow);
        expect(arrow.defaultPrevented).toBe(true);
        closeDialog();

        for (const init of [{ key: 'Tab' }, { key: 'Enter' }, { key: 'Control' }, { key: 'F5' }, { key: 'r', ctrlKey: true }]) {
            const key = new window.KeyboardEvent('keydown', { ...init, bubbles: true, cancelable: true });
            limit().dispatchEvent(key);
            expect(key.defaultPrevented, init.key).toBe(false);
            expect(dialog()).toBeNull();
        }

        const space = new window.KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true });
        limit().dispatchEvent(space);
        expect(space.defaultPrevented).toBe(true);
        closeDialog();
    });

    it('puts a value chosen anyway back to « Illimité »', async () => {
        await loadEditor('direct_link');
        limit().value = 'one_per_member';
        limit().dispatchEvent(new window.Event('change'));

        expect(limit().value).toBe('unlimited');
        expect(dialogTitle()).toBe('Connexion requise');
    });

    it('answers normally once the visibility asks for a login', async () => {
        await loadEditor('public');
        choose('identified');

        const press = new window.MouseEvent('mousedown', { bubbles: true, cancelable: true });
        limit().dispatchEvent(press);
        expect(press.defaultPrevented).toBe(false);
        expect(limit().hasAttribute('aria-disabled')).toBe(false);
        expect(dialog()).toBeNull();
    });
});

describe('switching to Public with fields drawn from the members', () => {
    it('names those fields and how to resolve it, changing nothing', async () => {
        await loadEditor('identified');
        choose('public');

        expect(dialogTitle()).toBe('Champs à adapter');
        expect([...dialog().querySelectorAll('li')].map((li) => li.textContent)).toEqual(['Enfants inscrits']);
        expect(dialog().textContent).toContain('choisissez « Liste manuelle »');
        closeDialog();

        document.getElementById('news-editor-form').dispatchEvent(new window.Event('submit'));
        const fields = JSON.parse(document.getElementById('fields_json_input').value);
        expect(fields.find((f) => f.label === 'Enfants inscrits').options_source).toBe('members');

        const warning = document.getElementById('news-access-members-warning');
        expect(warning.classList.contains('d-none')).toBe(false);
        expect(document.getElementById('news-access-members-fields').textContent).toBe('« Enfants inscrits »');
    });

    it('renames a field in the warning as it is typed', async () => {
        await loadEditor('public');
        openField('Enfants inscrits');
        const label = /** @type {HTMLInputElement} */ (document.querySelector('.news-field-label-input'));
        label.value = 'Animés inscrits';
        label.dispatchEvent(new window.Event('input'));

        expect(document.getElementById('news-access-members-fields').textContent).toBe('« Animés inscrits »');
    });

        it('says nothing between two visibilities without a login, nor without such a field', async () => {
        await loadEditor('public');
        choose('direct_link');
        expect(dialog()).toBeNull();

        await loadEditor('identified', FIELDS.filter((f) => f.options_source !== 'members'));
        choose('public');
        expect(dialog()).toBeNull();
    });
});
