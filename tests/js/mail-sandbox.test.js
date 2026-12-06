// Isolated JavaScript unit test — jsdom-simulated DOM only, no network.
// Exercises the REAL implementation in
// public/assets/js/mail-sandbox.js (imported below, never reimplemented
// here).
//
// This gate is convenience only: modules/test_tools compares the word
// again server-side and refuses the request outright when it does not
// match. What the test pins is that the button starts disabled and only
// opens on an exact match.
import { beforeEach, describe, expect, it, vi } from 'vitest';

const PAGE = `
    <form method="post" action="/test-tools/mail-sandbox/empty" id="sandbox-empty-form">
        <input type="text" id="sandbox-empty-keyword" name="confirmation"
               data-confirmation-word="VIDER" autocomplete="off">
        <button type="submit" id="sandbox-empty-submit" disabled>Tout supprimer</button>
    </form>`;

describe('mail-sandbox.js', () => {
    beforeEach(() => {
        vi.resetModules();
        document.body.innerHTML = PAGE;
    });

    const boot = () => import('../../public/assets/js/mail-sandbox.js');
    const field = () => document.getElementById('sandbox-empty-keyword');
    const submit = () => document.getElementById('sandbox-empty-submit');

    function type(value) {
        field().value = value;
        field().dispatchEvent(new Event('input'));
    }

    it('does nothing at all on a page without the gate', async () => {
        document.body.innerHTML = '<p>Une autre page</p>';
        await expect(boot()).resolves.toBeDefined();
    });

    it('leaves the button disabled until the word is typed', async () => {
        await boot();
        type('VID');

        expect(submit().disabled).toBe(true);
    });

    it('opens the button on an exact match', async () => {
        await boot();
        type('VIDER');

        expect(submit().disabled).toBe(false);
    });

    it('is case-sensitive and whitespace-sensitive', async () => {
        await boot();

        type('vider');
        expect(submit().disabled).toBe(true);
        type('VIDER ');
        expect(submit().disabled).toBe(true);
    });

    it('closes it again when the word is edited away', async () => {
        await boot();
        type('VIDER');
        type('VIDE');

        expect(submit().disabled).toBe(true);
    });

    it('never opens when the field carries no word at all', async () => {
        field().removeAttribute('data-confirmation-word');
        await boot();
        type('VIDER');

        expect(submit().disabled).toBe(true);
    });
});

// The « Destinataires autorisés » dialog (issue #1702). The server
// validates the whole list again on save; what is pinned here is the
// editing itself: Enter adds instead of saving, nothing is lost on an
// error, and closing without saving brings the saved list back.
const DIALOG = `
    <div class="modal" id="sandbox-recipients-dialog">
        <form method="post" action="/test-tools/mail-sandbox/recipients" id="sandbox-recipients-form"
              data-saved-recipients='["chef@exemple.be"]' data-max-recipients="3" novalidate>
            <input type="email" id="sandbox-recipient-input" name="recipients[]">
            <button type="button" id="sandbox-recipient-add">Ajouter</button>
            <div id="sandbox-recipient-feedback" role="alert"></div>
            <ul id="sandbox-recipient-list">
                <li><span>chef@exemple.be</span>
                    <input type="hidden" name="recipients[]" value="chef@exemple.be">
                    <button type="button" data-remove-recipient aria-label="Retirer chef@exemple.be">Retirer</button>
                </li>
            </ul>
            <p id="sandbox-recipient-empty" class="d-none">Aucune adresse autorisée</p>
        </form>
    </div>`;

describe('mail-sandbox.js — destinataires autorisés', () => {
    beforeEach(() => {
        vi.resetModules();
        document.body.innerHTML = DIALOG;
    });

    const boot = () => import('../../public/assets/js/mail-sandbox.js');
    const input = () => document.getElementById('sandbox-recipient-input');
    const feedback = () => document.getElementById('sandbox-recipient-feedback');
    const listed = () => Array.from(
        document.querySelectorAll('#sandbox-recipient-list input[type="hidden"]')
    ).map((field) => field.value);
    const empty = () => document.getElementById('sandbox-recipient-empty');

    function typeAndPressEnter(value) {
        input().value = value;
        const event = new KeyboardEvent('keydown', { key: 'Enter', cancelable: true });
        input().dispatchEvent(event);
        return event;
    }

    it('adds an address on Enter instead of saving the list', async () => {
        await boot();
        const event = typeAndPressEnter('  Animateur@Exemple.be ');

        expect(event.defaultPrevented).toBe(true);
        expect(listed()).toEqual(['chef@exemple.be', 'animateur@exemple.be']);
        expect(input().value).toBe('');
        expect(document.activeElement).toBe(input());
    });

    it('adds through the button as well, with a named remove button', async () => {
        await boot();
        input().value = 'animateur@exemple.be';
        document.getElementById('sandbox-recipient-add').click();

        const button = document.querySelectorAll('[data-remove-recipient]')[1];
        expect(button.getAttribute('aria-label')).toBe('Retirer animateur@exemple.be');
    });

    it('refuses a duplicate, whatever its case, and keeps what was typed', async () => {
        await boot();
        typeAndPressEnter('CHEF@exemple.be');

        expect(listed()).toEqual(['chef@exemple.be']);
        expect(feedback().textContent).toContain('figure déjà');
        expect(input().value).toBe('CHEF@exemple.be');
        expect(input().getAttribute('aria-invalid')).toBe('true');
    });

    it('refuses something that is not an address', async () => {
        await boot();
        typeAndPressEnter('pas-une-adresse');

        expect(listed()).toEqual(['chef@exemple.be']);
        expect(feedback().textContent).toContain("n'est pas une adresse e-mail valide");
    });

    it('refuses a wildcard: a whole domain is never an entry', async () => {
        await boot();
        typeAndPressEnter('*@exemple.be');

        expect(listed()).toEqual(['chef@exemple.be']);
        expect(feedback().textContent).toContain("n'est pas une adresse e-mail valide");
    });

    it('refuses an empty field', async () => {
        await boot();
        typeAndPressEnter('   ');

        expect(listed()).toEqual(['chef@exemple.be']);
        expect(feedback().textContent).toBe('Saisissez une adresse e-mail.');
    });

    it('stops at the maximum the server announced', async () => {
        await boot();
        typeAndPressEnter('a@exemple.be');
        typeAndPressEnter('b@exemple.be');
        typeAndPressEnter('c@exemple.be');

        expect(listed()).toHaveLength(3);
        expect(feedback().textContent).toContain('ne peut pas dépasser 3 adresses');
    });

    it('clears the error as soon as the address is edited', async () => {
        await boot();
        typeAndPressEnter('pas-une-adresse');
        input().dispatchEvent(new Event('input'));

        expect(feedback().textContent).toBe('');
        expect(input().hasAttribute('aria-invalid')).toBe(false);
    });

    it('removes an address, shows the empty state and keeps focus in the dialog', async () => {
        await boot();
        document.querySelector('[data-remove-recipient]').click();

        expect(listed()).toEqual([]);
        expect(empty().classList.contains('d-none')).toBe(false);
        expect(document.activeElement).toBe(input());
    });

    it('never shows the empty state while the saved list is unreadable', async () => {
        const form = document.getElementById('sandbox-recipients-form');
        form.dataset.savedRecipients = '[]';
        form.dataset.listUnreadable = '';
        document.getElementById('sandbox-recipient-list').innerHTML = '';
        await boot();

        typeAndPressEnter('autre@exemple.be');
        document.querySelector('[data-remove-recipient]').click();
        expect(empty().classList.contains('d-none')).toBe(true);

        document.getElementById('sandbox-recipients-dialog').dispatchEvent(new Event('hidden.bs.modal'));
        expect(empty().classList.contains('d-none')).toBe(true);
    });

    it('brings the saved list back when the dialog closes without saving', async () => {
        await boot();
        document.querySelector('[data-remove-recipient]').click();
        typeAndPressEnter('autre@exemple.be');
        input().value = 'en-cours@exemple.be';

        document.getElementById('sandbox-recipients-dialog').dispatchEvent(new Event('hidden.bs.modal'));

        expect(listed()).toEqual(['chef@exemple.be']);
        expect(input().value).toBe('');
        expect(empty().classList.contains('d-none')).toBe(true);
    });

    it('reopens the dialog after a refused save', async () => {
        const show = vi.fn();
        globalThis.bootstrap = { Modal: { getOrCreateInstance: () => ({ show }) } };
        document.getElementById('sandbox-recipients-form').setAttribute('data-open-on-load', '');
        try {
            await boot();
        } finally {
            delete globalThis.bootstrap;
        }

        expect(show).toHaveBeenCalledOnce();
    });

    it('leaves the dialog closed on an ordinary visit', async () => {
        const show = vi.fn();
        globalThis.bootstrap = { Modal: { getOrCreateInstance: () => ({ show }) } };
        try {
            await boot();
        } finally {
            delete globalThis.bootstrap;
        }

        expect(show).not.toHaveBeenCalled();
    });
});
