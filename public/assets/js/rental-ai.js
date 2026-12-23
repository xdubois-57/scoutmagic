/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 *
 * The AI helpers of a booking's managers (#1836, §6.36): the index of a meter
 * read off its photo, what a request leaves out, the summary of an exchange.
 *
 * **They only propose.** Nothing here saves anything: a reading lands in its
 * field highlighted until the manager edits it, the points and the summary
 * disappear on reload, and a draft goes into the « Écrire au locataire »
 * field of Messages, under what is already typed (#1966, lot E). A model
 * with nothing to offer says
 * « Pas de proposition de l'IA. » and changes nothing.
 *
 * The markup is the templates' (`views/management/_booking_frame.html.twig`
 * names the three addresses once; the meter rows, the dashboard card, the
 * summary card and the writing field carry `data-ai-*`). Everything is delegated on the document,
 * because rental-booking.js re-renders panels after every action. Every text
 * the server sends is written with `textContent`, never `innerHTML`.
 */

const NOTHING = 'Pas de proposition de l\'IA.';
/**
 * The missing points could not be looked for (#2002): said as such, never
 * as « nothing is missing » — nothing was checked.
 */
const NOT_CHECKED = 'L\'IA n\'a pas pu répondre : rien n\'a été vérifié.';

/** The address of one helper, from the frame's single declaration; '' when absent. */
export function urlOf(doc, name) {
    const root = doc.querySelector('[data-rental-ai]');

    return root instanceof HTMLElement ? (root.dataset[name] || '') : '';
}

/**
 * A reading as a number, however it was written (`1 234,56`, `813.07`), or
 * null.
 *
 * @param {string} text
 * @returns {number|null}
 */
export function parseIndex(text) {
    const cleaned = String(text).replace(/[\s\u00a0]/g, '').replace(',', '.');
    if (!/^-?\d+(\.\d+)?$/.test(cleaned)) {
        return null;
    }

    return Number(cleaned);
}

/**
 * @param {string} a
 * @param {string} b
 * @returns {boolean}
 */
export function sameIndex(a, b) {
    const x = parseIndex(a);
    const y = parseIndex(b);

    return x !== null && y !== null && x === y;
}

/**
 * @param {string} message
 * @param {'error'|'info'} [variant] an error by default: most toasts here say nothing came back
 */
function toast(message, variant = 'error') {
    window.ScoutMagicToast?.show(message, { variant });
}

/**
 * @param {HTMLButtonElement|null} button
 * @param {boolean} busy
 */
function busy(button, busy) {
    if (button) {
        window.ScoutMagicAiButton?.setBusy(button, busy);
    }
}

// ── Meter ───────────────────────────────────────────────────────────────

/** @type {WeakMap<HTMLFormElement, File|null>} the photo waiting in each reading's form */
const waiting = new WeakMap();

/**
 * @param {HTMLFormElement} form
 * @returns {{field: HTMLInputElement|null, note: HTMLElement|null, wand: HTMLButtonElement|null}}
 */
function parts(form) {
    return {
        field: /** @type {HTMLInputElement|null} */ (form.querySelector('input[name="value"]')),
        note: /** @type {HTMLElement|null} */ (form.querySelector('[data-ai-meter-note]')),
        wand: /** @type {HTMLButtonElement|null} */ (form.querySelector('[data-ai-meter-read]')),
    };
}

/**
 * Puts a reading proposed by the model where the manager can see it —
 * never over a value they typed (D4).
 *
 * @param {HTMLFormElement} form
 * @param {string} value
 * @returns {void}
 */
export function proposeReading(form, value) {
    const { field, note } = parts(form);
    if (field === null || note === null) {
        return;
    }
    note.replaceChildren();
    const typed = field.value.trim();
    if (typed === '') {
        fill(field, note, value);

        return;
    }
    if (sameIndex(typed, value)) {
        return;
    }

    note.append('Lu sur la photo : ' + value + ' · ');
    const use = document.createElement('button');
    use.type = 'button';
    use.className = 'btn btn-outline-secondary btn-sm py-0 ms-1';
    use.dataset.aiUse = value;
    use.textContent = 'Utiliser';
    note.appendChild(use);
}

/**
 * @param {HTMLInputElement} field
 * @param {HTMLElement} note
 * @param {string} value
 * @returns {void}
 */
function fill(field, note, value) {
    field.value = value;
    field.classList.add('ai-proposed');
    note.textContent = 'Lu sur la photo par l\'IA — vérifiez avant d\'enregistrer.';
}

/**
 * Reads the index on the photo — the one waiting in the form, else the one
 * saved with the reading — and proposes it.
 *
 * @param {HTMLFormElement} form
 * @returns {Promise<void>}
 */
export async function readMeter(form) {
    const { note, wand } = parts(form);
    const url = urlOf(document, 'aiMeterUrl');
    // One reading at a time per reading: a second click, or a photo picked
    // while the first is read, must not ask twice.
    if (url === '' || note === null || reading.has(form)) {
        return;
    }
    reading.add(form);
    const generation = generationOf(form);
    busy(wand, true);
    try {
        const photo = await photoOf(form, wand);
        if (photo === null) {
            return;
        }
        note.textContent = 'Lecture de la photo…';
        const data = await askAboutPhoto(url, photo);
        // The photo changed or went away while it was read: the answer is
        // about something no longer there.
        if (generation !== generationOf(form)) {
            note.replaceChildren();

            return;
        }
        note.replaceChildren();
        if (typeof data?.value === 'string' && data.value !== '') {
            proposeReading(form, data.value);
        } else {
            toast(NOTHING);
        }
    } catch {
        note.replaceChildren();
        toast(NOTHING);
    } finally {
        reading.delete(form);
        busy(wand, false);
        syncWand(form);
    }
}

/** @type {WeakSet<HTMLFormElement>} the readings under way */
const reading = new WeakSet();

/** @type {WeakMap<HTMLFormElement, number>} bumped each time a form's photo changes */
const generations = new WeakMap();

/** @param {HTMLFormElement} form */
function generationOf(form) {
    return generations.get(form) ?? 0;
}

/**
 * The photo to read: the one waiting in the form, else the one saved with
 * the reading, else null.
 *
 * @param {HTMLFormElement} form
 * @param {HTMLButtonElement|null} wand
 * @returns {Promise<Blob|null>}
 */
async function photoOf(form, wand) {
    const chosen = waiting.get(form) ?? null;
    if (chosen !== null || !wand?.dataset.aiPhotoUrl) {
        return chosen;
    }
    const saved = await fetch(wand.dataset.aiPhotoUrl, { credentials: 'same-origin' });

    return await saved.blob();
}

/**
 * @param {string} url
 * @param {Blob} photo
 * @returns {Promise<{value?: string}|null>} the answer when it is a success
 */
async function askAboutPhoto(url, photo) {
    const body = new FormData();
    body.append('photo', photo, 'compteur.jpg');
    body.append('_csrf_token', window.ScoutMagicApi.csrfToken());
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'X-CSRF-Token': window.ScoutMagicApi.csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body,
        credentials: 'same-origin',
    });
    const data = await response.json().catch(() => null);

    return data?.success === true ? data : null;
}

/**
 * The wand reads a photo, so it waits for one: chosen now, or saved.
 *
 * @param {HTMLFormElement} form
 * @returns {void}
 */
function syncWand(form) {
    const { wand } = parts(form);
    if (wand && wand.dataset.busy !== '1') {
        wand.disabled = (waiting.get(form) ?? null) === null && !wand.dataset.aiPhotoUrl;
    }
}

// ── Cards: what is missing, the summary ─────────────────────────────────

/**
 * @param {string} url
 * @returns {Promise<any|null>} the answer when it is a success, else null
 */
async function ask(url) {
    if (url === '') {
        return null;
    }
    const result = await window.ScoutMagicApi.postJson(url, {});
    const data = result?.data;

    return data?.success === true ? data : null;
}

/**
 * @param {HTMLElement} card
 * @param {HTMLButtonElement|null} wand
 * @returns {Promise<void>}
 */
export async function runMissing(card, wand) {
    busy(wand, true);
    try {
        const list = card.querySelector('[data-ai-items]');
        const none = card.querySelector('[data-ai-none]');
        // A new check forgets the last one's conclusion: a failed retry
        // must not leave « nothing is missing » on screen.
        none?.setAttribute('hidden', '');
        if (none) {
            none.textContent = '';
        }
        if (list instanceof HTMLElement) {
            list.hidden = true;
        }
        card.querySelector('[data-ai-by]')?.setAttribute('hidden', '');
        const data = await ask(urlOf(document, 'aiMissingUrl'));
        if (data === null || !Array.isArray(data.items) || !(list instanceof HTMLElement)) {
            toast(NOT_CHECKED);

            return;
        }
        card.querySelector('[data-ai-wait]')?.setAttribute('hidden', '');
        if (data.none === true) {
            // The model answered and nothing is left to ask (#2002): said
            // plainly, with the next step as the booking's rules give it.
            list.hidden = true;
            card.querySelector('[data-ai-by]')?.setAttribute('hidden', '');
            if (none instanceof HTMLElement) {
                none.textContent = [data.message, data.next_step]
                    .filter((/** @type {unknown} */ part) => typeof part === 'string' && part !== '')
                    .join(' ');
                none.hidden = false;
            }

            return;
        }
        none?.setAttribute('hidden', '');
        list.replaceChildren(...data.items.map((/** @type {string} */ item) => {
            const li = document.createElement('li');
            li.textContent = String(item);

            return li;
        }));
        list.hidden = false;
        card.querySelector('[data-ai-by]')?.removeAttribute('hidden');
    } finally {
        busy(wand, false);
    }
}

// ── The writing field: a draft of what to ask ───────────────────────────

/**
 * Puts the draft under what the manager already typed — never over it.
 *
 * @param {HTMLTextAreaElement} field
 * @param {string} draft
 * @returns {void}
 */
export function placeDraft(field, draft) {
    const typed = field.value;
    field.value = typed.trim() === '' ? draft : typed.trimEnd() + '\n\n' + draft;
    field.dispatchEvent(new Event('input', { bubbles: true }));
}

/**
 * The wand of « Écrire au locataire » (#1966, lot E): what is left to ask
 * the renter, from the booking as it stands (#2002), as the draft of the
 * message that asks it, written into the field for the manager to read and
 * complete before sending. Nothing left to ask writes nothing.
 *
 * @param {HTMLFormElement} form
 * @param {HTMLButtonElement|null} wand
 * @returns {Promise<void>}
 */
export async function runDraft(form, wand) {
    const field = form.querySelector('textarea[name="body"]');
    if (!(field instanceof HTMLTextAreaElement)) {
        return;
    }
    busy(wand, true);
    try {
        const data = await ask(urlOf(document, 'aiMissingUrl'));
        if (data !== null && data.none === true) {
            // Nothing left to ask: no draft, and no reason to write (#2002).
            toast(typeof data.message === 'string' ? data.message : NOTHING, 'info');

            return;
        }
        if (data === null || typeof data.draft !== 'string' || data.draft === '') {
            toast(NOT_CHECKED);

            return;
        }
        placeDraft(field, data.draft);
        form.querySelector('[data-ai-by]')?.removeAttribute('hidden');
        field.focus();
    } catch {
        toast(NOT_CHECKED);
    } finally {
        busy(wand, false);
    }
}

/**
 * @param {HTMLElement} card
 * @param {HTMLButtonElement|null} wand
 * @returns {Promise<void>}
 */
export async function runSummary(card, wand) {
    busy(wand, true);
    try {
        const data = await ask(urlOf(document, 'aiSummaryUrl'));
        const target = card.querySelector('[data-ai-summary]');
        if (data === null || typeof data.summary !== 'string' || !(target instanceof HTMLElement)) {
            toast(NOTHING);

            return;
        }
        target.textContent = data.summary;
        target.hidden = false;
        card.querySelector('[data-ai-by]')?.removeAttribute('hidden');
        card.querySelector('[data-ai-wait]')?.setAttribute('hidden', '');
    } finally {
        busy(wand, false);
    }
}

// ── Wiring ──────────────────────────────────────────────────────────────

/**
 * « Utiliser » under a meter: the value read goes into the field.
 *
 * @param {HTMLElement} use
 * @returns {void}
 */
function useReading(use) {
    const form = use.closest('form');
    const { field, note } = form ? parts(form) : { field: null, note: null };
    if (field && note) {
        note.replaceChildren();
        fill(field, note, use.dataset.aiUse || '');
    }
}

/**
 * The wand of a card: which helper it runs depends on its card.
 *
 * @param {HTMLButtonElement} run
 * @returns {void}
 */
function runCard(run) {
    const card = /** @type {HTMLElement|null} */ (run.closest('[data-ai-card]'));
    if (card?.dataset.aiCard === 'missing') {
        void runMissing(card, run);
    } else if (card?.dataset.aiCard === 'summary') {
        void runSummary(card, run);
    }
}

/**
 * One delegated click handler for every control of the helpers.
 *
 * @param {Event} event
 * @returns {void}
 */
function onClick(event) {
    const target = /** @type {HTMLElement} */ (event.target);
    const use = target.closest?.('[data-ai-use]');
    if (use instanceof HTMLElement) {
        useReading(use);

        return;
    }

    const meter = target.closest?.('[data-ai-meter-read]');
    if (meter instanceof HTMLButtonElement) {
        const form = meter.closest('form');
        if (form) {
            void readMeter(form);
        }

        return;
    }

    const run = target.closest?.('[data-ai-run]');
    if (run instanceof HTMLButtonElement) {
        runCard(run);

        return;
    }

    const draft = target.closest?.('[data-ai-draft]');
    const form = draft instanceof HTMLButtonElement ? draft.closest('form') : null;
    if (draft instanceof HTMLButtonElement && form) {
        void runDraft(form, draft);
    }
}

/**
 * @param {Document} doc
 * @returns {void}
 */
export function wire(doc) {
    // Once per document: a second wiring would ask the model twice.
    if (/** @type {any} */ (doc).scoutMagicRentalAiWired === true) {
        return;
    }
    /** @type {any} */ (doc).scoutMagicRentalAiWired = true;

    doc.addEventListener('click', onClick);

    // A photo is read as soon as it is chosen (D3).
    doc.addEventListener('photo-tile:changed', (event) => {
        const form = /** @type {HTMLElement} */ (event.target).closest?.('form[data-ai-meter]');
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        const detail = /** @type {CustomEvent} */ (event).detail || {};
        const files = Array.isArray(detail.files) ? detail.files : [];
        waiting.set(form, files[0] ?? null);
        generations.set(form, generationOf(form) + 1);
        syncWand(form);
        if (Array.isArray(detail.added) && detail.added.length > 0) {
            void readMeter(form);
        }
    });

    // A value the manager edits is theirs again: no highlight, no note.
    doc.addEventListener('input', (event) => {
        const field = /** @type {HTMLElement} */ (event.target);
        if (field instanceof HTMLInputElement && field.classList.contains('ai-proposed')) {
            field.classList.remove('ai-proposed');
            const form = field.closest('form');
            form?.querySelector('[data-ai-meter-note]')?.replaceChildren();
        }
    });

    // A panel re-rendered by rental-booking.js brings new forms, whose wand
    // starts disabled even when a photo is saved.
    const syncAll = () => doc.querySelectorAll('form[data-ai-meter]').forEach((form) => {
        if (form instanceof HTMLFormElement) {
            syncWand(form);
        }
    });
    doc.addEventListener('rental-booking:refreshed', syncAll);
    syncAll();
}

wire(document);
