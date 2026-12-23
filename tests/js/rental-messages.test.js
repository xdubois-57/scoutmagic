// Isolated JavaScript unit test — jsdom only, no PHP server, no network.
// Exercises the REAL public/assets/js/rental-messages.js (#1966, D9; #1998):
// the « Messages » page of a booking opens at the bottom, and its writing
// dialog opens by itself when it was asked for or holds a refused message.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { openAtTheBottom, wire, wireSending, wireWriting } from '../../public/assets/js/rental-messages.js';

const show = vi.fn();
const hide = vi.fn();

function page({ separator = false, draft = '' } = {}) {
    document.body.innerHTML = `
        <div data-thread>
            <div data-automatic>Contrat envoyé</div>
            ${separator ? '<div data-unread-separator>Nouveaux messages</div>' : ''}
            <div data-renter-message="1">Bonjour</div>
        </div>
        <div data-thread-end></div>
        <div id="write-to-renter-modal">
            <form id="ecrire-au-locataire"><textarea name="body">${draft}</textarea></form>
        </div>`;
}

beforeEach(() => {
    show.mockReset();
    hide.mockReset();
    Element.prototype.scrollIntoView = vi.fn();
    globalThis.bootstrap = { Modal: { getOrCreateInstance: vi.fn(() => ({ show, hide })) } };
});

afterEach(() => {
    delete globalThis.bootstrap;
    window.history.replaceState(null, '', '/');
});

describe('where the page opens', () => {
    it('starts at the new messages when there are some', () => {
        page({ separator: true });
        openAtTheBottom(document);
        expect(document.querySelector('[data-unread-separator]').scrollIntoView)
            .toHaveBeenCalledWith({ block: 'start' });
    });

    it('otherwise ends at the bottom of the conversation', () => {
        page();
        const spy = vi.fn();
        Element.prototype.scrollIntoView = spy;
        openAtTheBottom(document);
        expect(spy).toHaveBeenCalledWith({ block: 'end' });
        expect(spy.mock.contexts[0]).toBe(document.querySelector('[data-thread-end]'));
    });
});

describe('the writing dialog', () => {
    it('stays closed on an ordinary visit', () => {
        page();
        wireWriting(document, '');
        expect(show).not.toHaveBeenCalled();
    });

    it('opens when the dashboard button asked for it, once', () => {
        window.history.replaceState(null, '', '/messages?x=1#ecrire-au-locataire');
        page();
        wire(document);
        expect(show).toHaveBeenCalledTimes(1);
        expect(window.location.hash).toBe('');
        expect(window.location.search).toBe('?x=1');
    });

    it('opens on the message the server refused, and keeps it', () => {
        page({ draft: 'Les clés sont chez le voisin.' });
        wireWriting(document, '');
        expect(show).toHaveBeenCalledTimes(1);
        expect(document.querySelector('textarea').value).toBe('Les clés sont chez le voisin.');
    });

    it('focuses its field, the caret after what is there', () => {
        page({ draft: 'Bonjour' });
        wireWriting(document, '');
        document.querySelector('#write-to-renter-modal').dispatchEvent(new Event('shown.bs.modal'));
        const field = document.querySelector('textarea');
        expect(document.activeElement).toBe(field);
        expect(field.selectionStart).toBe(7);
    });

    it('is optional: a booking nobody can write to still opens at the bottom', () => {
        page();
        document.querySelector('#write-to-renter-modal').remove();
        wire(document);
        expect(show).not.toHaveBeenCalled();
        expect(Element.prototype.scrollIntoView).toHaveBeenCalled();
    });
});

describe('a message sent without leaving the page (#2003)', () => {
    const KEY = 'a'.repeat(32);
    const tell = (name, detail) => document.querySelector('form')
        .dispatchEvent(new CustomEvent('rental-booking:' + name, { bubbles: true, detail }));
    const field = () => document.querySelector('textarea');
    const key = () => document.querySelector('[name="message_key"]').value;

    beforeEach(() => {
        document.body.innerHTML = `
            <div class="modal" id="write-to-renter-modal">
                <form data-thread-message-form>
                    <input type="hidden" name="message_key" value="${KEY}">
                    <textarea name="body">Bonjour</textarea>
                    <p data-ai-by>Brouillon</p>
                </form>
            </div>
            <div data-thread-end></div>`;
        window.ScoutMagicToast = { show: vi.fn() };
        wireSending(document);
    });

    it('empties the field, renews its key, closes the dialog, then shows the end', () => {
        const data = { success: true, message_kept: true };
        tell('sending');
        expect(field().readOnly).toBe(true);
        tell('answered', data);
        expect(field().readOnly).toBe(false);
        expect(field().value).toBe('');
        expect(key()).toMatch(/^[0-9a-f]{32}$/);
        expect(key()).not.toBe(KEY);
        expect(document.querySelector('[data-ai-by]').hidden).toBe(true);
        expect(hide).toHaveBeenCalledTimes(1);

        tell('shown', { data, refreshed: true });
        expect(Element.prototype.scrollIntoView).toHaveBeenCalledWith({ block: 'end' });
        expect(window.ScoutMagicToast.show).not.toHaveBeenCalled();
    });

    it('treats a message kept whose e-mail failed the same: « Renvoyer » is in the thread', () => {
        tell('answered', { success: false, message_kept: true });
        expect(field().value).toBe('');
        expect(hide).toHaveBeenCalled();
    });

    it.each([
        ['refused', { success: false, message: 'Trop long' }],
        ['unanswered', null],
    ])('keeps the words, the key and the dialog when it is %s', (_, data) => {
        tell('sending');
        tell('answered', data);
        expect(field().value).toBe('Bonjour');
        expect(field().readOnly).toBe(false);
        expect(key()).toBe(KEY);
        expect(hide).not.toHaveBeenCalled();
    });

    it('says to reload when the thread could not be re-read', () => {
        tell('shown', { data: { message_kept: true }, refreshed: false });
        expect(window.ScoutMagicToast.show.mock.calls[0][0]).toContain('rechargez');
        expect(Element.prototype.scrollIntoView).not.toHaveBeenCalled();
    });
});
