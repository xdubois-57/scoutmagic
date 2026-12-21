/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Flattens a renter's signed PDF in the manager's browser (#1947), when the
// host's Ghostscript is absent or failed on it: what the screen shows —
// annotations drawn on the page, form fields filled in — becomes the page
// itself, so the review copy FPDI imports, and the contract countersigned
// from it, still show the renter's signature, stamp or typed text.
//
// A module Web Worker, started by rental-review-copy.js only when the
// server answers that the browser must do it: MuPDF.js and its 10 MB of
// WebAssembly (public/assets/vendor/mupdf/, downloaded at build time — see
// scripts/fetch-vendored-assets.sh) are never fetched otherwise. Working
// here keeps the page responsive while a long scan is processed; the page
// terminates this worker as soon as it answers, which frees all of it.
//
// The engine is MuPDF's own: `PDFDocument.bake()` writes every annotation's
// and widget's appearance into the page content (the API the issue asks
// for, rather than a print or a home-made renderer). Two things are done
// around it, both to show what a screen shows and nothing a screen hides:
//
//   - An annotation flagged Hidden or NoView is deleted first. MuPDF bakes
//     it otherwise, and a stamp the author kept off the screen would be
//     drawn into the contract (tests/AnnotatedPdf::hiddenAnnotation()).
//     So is one tied (/OC) to a layer the default view hides: the bake
//     draws it into the page content, outside any layer, where the
//     re-write below can no longer tell it was hidden. A visibility this
//     file cannot work out (a visibility expression, /VE) is refused
//     rather than guessed.
//   - A document with optional content (layers) is re-written, after the
//     bake, through MuPDF's PDF writer, which draws each page as the
//     default view shows it. Saved as it is, a layer the default view
//     hides would still be in the page; FPDI drops the catalog that hides
//     it, and the layer would appear (AnnotatedPdf::layers()).
//
// The PDF's own JavaScript is never run: MuPDF.js runs none unless asked
// (`enableJS()`), and nothing here asks. The result is saved with a classic
// cross-reference table and no object streams, which FPDI's free parser
// reads — the very files (a phone's scanner) it cannot read as they come.
// The server checks it again and re-imports it with FPDI; the manager
// reviews it before countersigning.
//
// Protocol: the page posts `{ bytes: ArrayBuffer, mupdfUrl: string }`; this
// worker posts `{ type: 'progress', stage }` (`loading`, `flattening`,
// `saving`, `checking`), then `{ type: 'done', pdf: ArrayBuffer, pages }`
// or `{ type: 'error', message }` — message null unless it is one of this
// file's French refusals. flattenPdf() is exported for the unit
// tests (tests/js/pdf-flatten-worker.test.js), which run it against the
// real MuPDF.js in Node.

/** Annotation flags that keep an annotation off the screen: Hidden (2) and NoView (32). */
const OFF_SCREEN_FLAGS = 2 | 32;

/** How far a page's size may move, in points, before the result is refused. */
const BOUNDS_TOLERANCE = 0.5;

/** MuPDF's save options: streams compressed, unused objects dropped, encryption removed. */
const SAVE_OPTIONS = 'compress,garbage=compact,encrypt=none';

/**
 * A refusal this file words for the manager, in French — told apart from
 * MuPDF's own errors, which are English and technical and never shown.
 *
 * @param {string} message
 * @returns {Error}
 */
function refusal(message) {
    const error = new Error(message);
    /** @type {any} */ (error).refusal = true;
    return error;
}

/**
 * The flattened PDF and its page count.
 *
 * @param {any} mupdf the MuPDF.js module
 * @param {Uint8Array} bytes the renter's PDF, as received
 * @param {(stage: string) => void} [progress]
 * @returns {{ pdf: Uint8Array, pages: number }}
 */
export function flattenPdf(mupdf, bytes, progress) {
    const say = progress || function () { /* no progress wanted */ };
    /** @type {Array<{ destroy: () => void }>} */
    const owned = [];
    /**
     * @template T
     * @param {T} object
     * @returns {T}
     */
    function keep(object) {
        owned.push(/** @type {any} */ (object));
        return object;
    }

    try {
        const doc = keep(mupdf.Document.openDocument(bytes, 'application/pdf')).asPDF();
        if (!doc) {
            throw refusal('Ce fichier n\'est pas un PDF.');
        }
        if (doc.needsPassword()) {
            throw refusal('Ce PDF est protégé par un mot de passe.');
        }
        const count = doc.countPages();
        if (count < 1) {
            throw refusal('Ce PDF n\'a aucune page.');
        }

        const bounds = [];
        for (let i = 0; i < count; i++) {
            const page = keep(doc.loadPage(i));
            bounds.push(page.getBounds());
            for (const annotation of page.getAnnotations().concat(page.getWidgets())) {
                keep(annotation);
                if ((annotation.getFlags() & OFF_SCREEN_FLAGS) || hiddenByLayer(doc, annotation.getObject())) {
                    page.deleteAnnotation(annotation);
                }
            }
        }

        say('flattening');
        doc.bake(true, true);

        say('saving');
        const pdf = hasOptionalContent(doc)
            ? rewrittenAsShown(mupdf, doc, count, keep)
            : copyOf(keep(doc.saveToBuffer(SAVE_OPTIONS)));

        say('checking');
        assertSamePages(mupdf, pdf, bounds, keep);

        return { pdf: pdf, pages: count };
    } finally {
        for (let i = owned.length - 1; i >= 0; i--) {
            try {
                owned[i].destroy();
            } catch {
                // Already freed with its document: nothing left to release.
            }
        }
    }
}

/**
 * Whether an annotation is tied (/OC) to optional content the document's
 * default view hides: an optional content group switched off, or a
 * membership dictionary whose policy its groups leave off.
 *
 * @param {any} doc
 * @param {any} annotation the annotation's dictionary
 * @returns {boolean}
 */
function hiddenByLayer(doc, annotation) {
    const content = annotation.get('OC');
    if (content.isNull()) {
        return false;
    }
    if (!content.get('VE').isNull()) {
        throw refusal('Ce PDF montre ou masque ses annotations selon une règle de calques que votre navigateur ne '
            + 'sait pas lire.');
    }
    if (!content.get('Type').isName() || content.get('Type').asName() !== 'OCMD') {
        return !groupIsOn(doc, content);
    }

    // Only the groups the dictionary really names: a null, a dictionary
    // written inline or a reference to an object gone is ignored, as the
    // standard says (ISO 32000-1, section 8.11.2.2) — never scored as on,
    // which would show what the layers hide.
    const groups = [];
    const named = function (/** @type {any} */ group) {
        if (group.isIndirect() && group.isDictionary()) {
            groups.push(group);
        }
    };
    const listed = content.get('OCGs');
    if (listed.isArray()) {
        listed.forEach(named);
    } else {
        named(listed);
    }
    if (groups.length === 0) {
        return false;
    }
    const on = groups.map(function (group) { return groupIsOn(doc, group); });
    const policy = content.get('P').isName() ? content.get('P').asName() : 'AnyOn';

    return !visibleUnder(policy, on);
}

/**
 * Whether a membership dictionary's policy shows its content, given which
 * of its groups are on. The name is the PDF's, so a renter's: it is
 * matched against the four the standard names and nothing else — never
 * looked up in an object, where `constructor` or `__proto__` would answer
 * — and any other is read as the default, AnyOn.
 *
 * @param {string} policy
 * @param {boolean[]} on
 * @returns {boolean}
 */
function visibleUnder(policy, on) {
    switch (policy) {
        case 'AllOn':
            return on.every(Boolean);
        case 'AnyOff':
            return on.some(function (value) { return !value; });
        case 'AllOff':
            return on.every(function (value) { return !value; });
        default:
            return on.some(Boolean);
    }
}

/**
 * Whether an optional content group is on in the default configuration
 * (/OCProperties /D): its BaseState, then the /ON and /OFF lists.
 *
 * @param {any} doc
 * @param {any} group
 * @returns {boolean}
 */
function groupIsOn(doc, group) {
    const view = doc.getTrailer().get('Root').get('OCProperties').get('D');
    if (view.isNull()) {
        return true;
    }
    const listedIn = function (/** @type {string} */ key) {
        const list = view.get(key);
        let found = false;
        if (list.isArray()) {
            list.forEach(function (/** @type {any} */ entry) {
                found = found || sameObject(entry, group);
            });
        }
        return found;
    };
    const base = view.get('BaseState').isName() ? view.get('BaseState').asName() : 'ON';
    if (base === 'OFF') {
        return listedIn('ON');
    }
    return !listedIn('OFF');
}

/**
 * Whether two PDF objects are the same indirect object.
 *
 * @param {any} a
 * @param {any} b
 * @returns {boolean}
 */
function sameObject(a, b) {
    return a.isIndirect() && b.isIndirect() && a.asIndirect() === b.asIndirect();
}

/**
 * Whether the document declares optional content (layers).
 *
 * @param {any} doc
 * @returns {boolean}
 */
function hasOptionalContent(doc) {
    const properties = doc.getTrailer().get('Root').get('OCProperties');
    return !properties.isNull();
}

/**
 * Every page re-drawn through MuPDF's PDF writer, as the default view shows
 * it: hidden layers are left out rather than carried along.
 *
 * @param {any} mupdf
 * @param {any} doc
 * @param {number} count
 * @param {<T>(object: T) => T} keep
 * @returns {Uint8Array}
 */
function rewrittenAsShown(mupdf, doc, count, keep) {
    const buffer = keep(new mupdf.Buffer());
    const writer = keep(new mupdf.DocumentWriter(buffer, 'pdf', 'compress'));
    for (let i = 0; i < count; i++) {
        const page = keep(doc.loadPage(i));
        const device = writer.beginPage(page.getBounds());
        page.run(device, mupdf.Matrix.identity);
        writer.endPage();
    }
    writer.close();
    return copyOf(buffer);
}

/**
 * A copy of a MuPDF buffer's bytes, which live in the WebAssembly memory
 * freed with the buffer.
 *
 * @param {any} buffer
 * @returns {Uint8Array}
 */
function copyOf(buffer) {
    return buffer.asUint8Array().slice();
}

/**
 * Refuses a result that lost or resized a page, or kept an annotation or
 * a layer — what the server would otherwise re-import as complete.
 *
 * @param {any} mupdf
 * @param {Uint8Array} pdf
 * @param {number[][]} bounds the original pages' bounds
 * @param {<T>(object: T) => T} keep
 */
function assertSamePages(mupdf, pdf, bounds, keep) {
    const doc = keep(mupdf.Document.openDocument(pdf, 'application/pdf')).asPDF();
    if (doc?.countPages() !== bounds.length) {
        throw refusal('La copie aplatie n\'a pas toutes les pages de l\'originale.');
    }
    if (hasOptionalContent(doc)) {
        throw refusal('La copie aplatie garde des calques.');
    }
    for (let i = 0; i < bounds.length; i++) {
        const page = keep(doc.loadPage(i));
        const after = page.getBounds();
        const resized = after.some(function (value, index) {
            return Math.abs(value - bounds[i][index]) > BOUNDS_TOLERANCE;
        });
        if (resized) {
            throw refusal('La page ' + (i + 1) + ' de la copie aplatie n\'a plus les dimensions de l\'originale.');
        }
        if (page.getAnnotations().length > 0 || page.getWidgets().length > 0) {
            throw refusal('La page ' + (i + 1) + ' de la copie aplatie garde des annotations.');
        }
    }
}

// The worker itself: only when this file runs as one, never when the unit
// tests import it.
const scope = /** @type {any} */ (globalThis);

/**
 * Posts to the page that started the worker.
 *
 * @param {any} message
 * @param {Transferable[]} [transfer]
 */
function answer(message, transfer) {
    scope.postMessage(message, transfer || []);
}

if (scope.constructor?.name === 'DedicatedWorkerGlobalScope') {
    scope.addEventListener('message', function (/** @type {MessageEvent} */ event) {
        const data = event.data || {};
        answer({ type: 'progress', stage: 'loading' });
        import(String(data.mupdfUrl))
            .then(function (mupdf) {
                const result = flattenPdf(mupdf, new Uint8Array(data.bytes), function (stage) {
                    answer({ type: 'progress', stage: stage });
                });
                const out = result.pdf.buffer;
                answer({ type: 'done', pdf: out, pages: result.pages }, [out]);
            })
            .catch(function (/** @type {any} */ error) {
                // Only this file's own sentences reach the page; MuPDF's
                // are for a console, not for a manager.
                answer({ type: 'error', message: error?.refusal ? String(error.message) : null });
            });
    });
}
