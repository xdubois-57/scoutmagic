// Isolated JavaScript unit test — jsdom only, no PHP server, no network.
// Exercises the REAL public/assets/js/rental-messages.js (#1966, D9; #1998):
// the « Messages » page of a booking opens at the bottom, and its writing
// dialog opens by itself when it was asked for or holds a refused message.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { openAtTheBottom, wire, wireWriting } from '../../public/assets/js/rental-messages.js';

const show = vi.fn();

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
    Element.prototype.scrollIntoView = vi.fn();
    globalThis.bootstrap = { Modal: { getOrCreateInstance: vi.fn(() => ({ show })) } };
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
