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
 * - **A message sent stays on the page** (#2003, `wireSending()`): the form
 *   is posted by rental-booking.js, which says how it went.
 *
 * The renter's own « Messages » page
 * (modules/rental/views/public/tracking_messages.html.twig) is read and
 * written to the same way, its form in the page rather than in a dialog.
 *
 * Without JavaScript the page reads the same, from the top, with the form
 * at its end.
 */

export const WRITE_HASH = '#ecrire-au-locataire';

const NOT_REFRESHED = 'Votre message est enregistré, mais la page ne s\'est pas mise à jour : rechargez-la pour le voir.';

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

/** What tells one message from the next (`Mail\MessageSubmission`). */
function newKey() {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
}

/**
 * A message form posted without leaving the page. `message_kept` is the
 * server's word that the thread holds the message, e-mailed or not: only
 * then is the field emptied, its key renewed and the dialog closed — an
 * e-mail that failed is sent again with « Renvoyer », not by writing twice.
 * Anything else leaves the words where they are, under the same key, so
 * that « Envoyer » again cannot write a message already kept.
 *
 * @param {Document} doc
 * @returns {void}
 */
export function wireSending(doc) {
    const form = doc.querySelector('form[data-thread-message-form]');
    const field = form?.querySelector('textarea');
    if (!(form instanceof HTMLFormElement) || !(field instanceof HTMLTextAreaElement)) {
        return;
    }
    form.addEventListener('rental-booking:sending', () => {
        field.readOnly = true;
    });
    form.addEventListener('rental-booking:answered', (e) => {
        field.readOnly = false;
        if (/** @type {CustomEvent} */ (e).detail?.message_kept !== true) {
            return;
        }
        field.value = '';
        form.querySelector('[data-ai-by]')?.setAttribute('hidden', '');
        const key = form.querySelector('input[name="message_key"]');
        if (key instanceof HTMLInputElement) {
            key.value = newKey();
        }
        const modal = form.closest('.modal');
        if (modal !== null && typeof bootstrap !== 'undefined') {
            bootstrap.Modal.getOrCreateInstance(modal).hide();
        }
    });
    form.addEventListener('rental-booking:shown', (e) => {
        const { data, refreshed } = /** @type {CustomEvent} */ (e).detail;
        if (data?.message_kept !== true) {
            return;
        }
        if (!refreshed) {
            window.ScoutMagicToast.show(NOT_REFRESHED, { variant: 'warning' });

            return;
        }
        doc.querySelector('[data-thread-end]')?.scrollIntoView({ block: 'end' });
    });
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
    wireSending(doc);
}

wire(document);
