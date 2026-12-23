/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 *
 * A booking's « Messages » page (#1966, D9; #1998,
 * modules/rental/views/management/booking_messages.html.twig): a
 * conversation read from the bottom, and the dialog that adds to it.
 *
 * - **It opens on what came last** — the « Nouveaux messages » line when
 *   there is one, else the end of the thread.
 * - **« Écrire au locataire »** opens by itself when the dashboard's button
 *   sent the manager here (`#ecrire-au-locataire`), and when the server gave
 *   back a message it refused, so the words are in front of whoever wrote
 *   them. Cancelling keeps what was typed for the next opening.
 *
 * Without JavaScript the page reads the same, from the top, with the form
 * at its end.
 */

export const WRITE_HASH = '#ecrire-au-locataire';

/**
 * Where the page opens: the first new message, else the bottom of the
 * conversation.
 *
 * @param {Document} doc
 * @returns {void}
 */
export function openAtTheBottom(doc) {
    const separator = doc.querySelector('[data-unread-separator]');
    if (separator instanceof HTMLElement) {
        separator.scrollIntoView({ block: 'start' });

        return;
    }
    const end = doc.querySelector('[data-thread-end]');
    if (end instanceof HTMLElement) {
        end.scrollIntoView({ block: 'end' });
    }
}

/**
 * The writing dialog: focus on its field, the caret after what is already
 * there, and open at once when it was asked for.
 *
 * @param {Document} doc
 * @param {string} hash
 * @returns {void}
 */
export function wireWriting(doc, hash) {
    const modal = doc.querySelector('#write-to-renter-modal');
    const field = modal?.querySelector('textarea');
    if (!(modal instanceof HTMLElement) || !(field instanceof HTMLTextAreaElement)) {
        return;
    }
    modal.addEventListener('shown.bs.modal', () => {
        field.focus();
        field.setSelectionRange(field.value.length, field.value.length);
    });
    if ((hash === WRITE_HASH || field.value.trim() !== '') && typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }
    if (hash === WRITE_HASH) {
        // Asked for once: a reload, or coming back here, shows the thread.
        const { pathname, search } = doc.location;
        doc.defaultView?.history.replaceState(null, '', pathname + search);
    }
}

/**
 * @param {Document} doc
 * @returns {void}
 */
export function wire(doc) {
    if (doc.querySelector('[data-thread-end]') === null) {
        return;
    }
    const hash = doc.location?.hash ?? '';
    openAtTheBottom(doc);
    wireWriting(doc, hash);
}

wire(document);
