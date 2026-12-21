// Isolated JavaScript unit test — jsdom only, no PHP server, no network.
// Exercises the REAL public/assets/js/rental-messages.js (#1966, D9): the
// « Messages » page of a booking opens at the bottom and filters out the
// site's own e-mails on demand.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { applyFilter, currentFilter, openAtTheBottom, wire } from '../../public/assets/js/rental-messages.js';

function page({ separator = false } = {}) {
    document.body.innerHTML = `
        <div data-thread-filter hidden>
            <input type="radio" name="thread-filter" value="all" checked>
            <input type="radio" name="thread-filter" value="human">
        </div>
        <div data-thread>
            <div data-thread-auto>Contrat envoyé</div>
            ${separator ? '<div data-unread-separator>Nouveaux messages</div>' : ''}
            <div data-renter-message="1">Bonjour</div>
        </div>
        <div data-booking-panel="composer">
            <form id="ecrire-au-locataire"><textarea name="body"></textarea></form>
        </div>`;
}

beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
});

describe('the filter', () => {
    it('hides the automatic e-mails only with « Messages seulement »', () => {
        page();
        applyFilter(document, 'human');
        expect(document.querySelector('[data-thread-auto]').hidden).toBe(true);
        expect(document.querySelector('[data-renter-message]').hidden).toBe(false);
        applyFilter(document, 'all');
        expect(document.querySelector('[data-thread-auto]').hidden).toBe(false);
    });

    it('reads its choice off the checked radio', () => {
        page();
        expect(currentFilter(document)).toBe('all');
        document.querySelector('input[value="human"]').checked = true;
        expect(currentFilter(document)).toBe('human');
    });

    it('shows itself once wired, and keeps its choice after a refresh', () => {
        page();
        wire(document);
        const filter = document.querySelector('[data-thread-filter]');
        expect(filter.hidden).toBe(false);

        const human = document.querySelector('input[value="human"]');
        human.checked = true;
        human.dispatchEvent(new Event('change', { bubbles: true }));
        expect(document.querySelector('[data-thread-auto]').hidden).toBe(true);

        // rental-booking.js swaps the thread for a fresh render.
        document.querySelector('[data-thread]').innerHTML = '<div data-thread-auto>Facture</div>';
        document.dispatchEvent(new CustomEvent('rental-booking:refreshed'));
        expect(document.querySelector('[data-thread-auto]').hidden).toBe(true);
    });
});

describe('where the page opens', () => {
    it('focuses the field the dashboard button asked for', () => {
        page({ separator: true });
        openAtTheBottom(document, '#ecrire-au-locataire');
        expect(document.activeElement).toBe(document.querySelector('textarea'));
    });

    it('starts at the new messages when there are some', () => {
        page({ separator: true });
        openAtTheBottom(document, '');
        expect(document.querySelector('[data-unread-separator]').scrollIntoView)
            .toHaveBeenCalledWith({ block: 'start' });
    });

    it('otherwise ends at the bottom of the conversation', () => {
        page();
        const spy = vi.fn();
        Element.prototype.scrollIntoView = spy;
        openAtTheBottom(document, '');
        expect(spy).toHaveBeenCalledWith({ block: 'end' });
        expect(spy.mock.contexts[0]).toBe(document.querySelector('[data-booking-panel="composer"]'));
    });
});
