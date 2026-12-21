/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 *
 * A booking's « Messages » page (#1966, D9,
 * modules/rental/views/management/booking_messages.html.twig): a
 * conversation read from the bottom.
 *
 * - **It opens on what came last** — the « Nouveaux messages » line when
 *   there is one, else the writing field — and on the field itself, focused,
 *   when the dashboard's « Écrire au locataire » sent the manager here
 *   (`#ecrire-au-locataire`).
 * - **« Tout / Messages seulement »** hides the site's own e-mails, the grey
 *   lines (`data-thread-auto`). The choice survives the re-render
 *   rental-booking.js does after every action.
 *
 * Without JavaScript the filter stays hidden and every entry in view: the
 * page reads the same, from the top.
 */

/**
 * Shows or hides the site's own e-mails.
 *
 * @param {ParentNode} root
 * @param {string} mode `human` for « Messages seulement », anything else for « Tout »
 * @returns {void}
 */
export function applyFilter(root, mode) {
    root.querySelectorAll('[data-thread-auto]').forEach((line) => {
        if (line instanceof HTMLElement) {
            line.hidden = mode === 'human';
        }
    });
}

/**
 * The filter's current choice.
 *
 * @param {ParentNode} root
 * @returns {string}
 */
export function currentFilter(root) {
    const checked = root.querySelector('[data-thread-filter] input:checked');

    return checked instanceof HTMLInputElement ? checked.value : 'all';
}

/**
 * Where the page opens: the field when it was asked for, else the first new
 * message, else the bottom of the conversation.
 *
 * @param {Document} doc
 * @param {string} hash
 * @returns {void}
 */
export function openAtTheBottom(doc, hash) {
    const field = doc.querySelector('#ecrire-au-locataire textarea');
    if (hash === '#ecrire-au-locataire' && field instanceof HTMLTextAreaElement) {
        field.focus();

        return;
    }
    const separator = doc.querySelector('[data-unread-separator]');
    if (separator instanceof HTMLElement) {
        separator.scrollIntoView({ block: 'start' });

        return;
    }
    const end = doc.querySelector('[data-booking-panel="composer"]') ?? doc.querySelector('[data-thread]');
    if (end instanceof HTMLElement) {
        end.scrollIntoView({ block: 'end' });
    }
}

/**
 * @param {Document} doc
 * @returns {void}
 */
export function wire(doc) {
    const filter = doc.querySelector('[data-thread-filter]');
    if (!(filter instanceof HTMLElement)) {
        return;
    }
    filter.hidden = false;
    filter.addEventListener('change', () => applyFilter(doc, currentFilter(doc)));
    doc.addEventListener('rental-booking:refreshed', () => applyFilter(doc, currentFilter(doc)));
    openAtTheBottom(doc, doc.location?.hash ?? '');
}

wire(document);
