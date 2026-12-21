// @vitest-environment node
//
// Isolated JavaScript unit test of modules/rental/assets/js/pdf-flatten-worker.js
// (#1947), run against the REAL MuPDF.js from node_modules — the very
// library scripts/fetch-vendored-assets.sh downloads for the browser, at
// the version package-lock.json pins. Node, not jsdom: MuPDF.js loads its
// WebAssembly itself, and the worker's own listener stays off outside a
// DedicatedWorkerGlobalScope.
//
// The fixtures are built with MuPDF too, and read back by rendering: what
// matters is what the page draws once its annotations are gone, which is
// what FPDI imports and the countersigned contract shows.
import { describe, expect, it } from 'vitest';
import * as mupdf from 'mupdf';
import {
    flattenPdf,
    MAX_ANNOTATIONS,
    MAX_ORIGINAL_BYTES,
    MAX_PAGE_SIDE,
    MAX_PAGES,
    MUPDF_URL,
} from '../../modules/rental/assets/js/pdf-flatten-worker.js';

const BLUE = [0, 0, 255];
const WHITE = [255, 255, 255];

/**
 * A one-page PDF with a blue square annotation over [100,100]–[300,200],
 * optionally hidden, and optionally a red rectangle on a layer the default
 * view hides, over [100,600]–[300,700].
 *
 * @param {{ hidden?: boolean, layer?: boolean, pages?: number }} [options]
 * @returns {Uint8Array}
 */
function fixture(options = {}) {
    const doc = new mupdf.PDFDocument();
    const resources = doc.newDictionary();
    let content = '';
    if (options.layer) {
        const ocg = doc.addObject({ Type: doc.newName('OCG'), Name: 'Calque' });
        const properties = doc.newDictionary();
        properties.put('L1', ocg);
        resources.put('Properties', properties);
        const ocgs = doc.newArray();
        ocgs.push(ocg);
        const off = doc.newArray();
        off.push(ocg);
        const view = doc.newDictionary();
        view.put('OFF', off);
        const ocProperties = doc.newDictionary();
        ocProperties.put('OCGs', ocgs);
        ocProperties.put('D', view);
        doc.getTrailer().get('Root').put('OCProperties', ocProperties);
        content = '/OC /L1 BDC 1 0 0 rg 100 142 200 100 re f EMC';
    }
    for (let i = 0; i < (options.pages || 1); i++) {
        doc.insertPage(-1, doc.addPage(i === 0 ? [0, 0, 595, 842] : [0, 0, 842, 595], 0, resources, content));
    }
    const page = doc.loadPage(0);
    const square = page.createAnnotation('Square');
    square.setRect([100, 100, 300, 200]);
    square.setColor([0, 0, 1]);
    square.setInteriorColor([0, 0, 1]);
    if (options.hidden) square.setFlags(32); // NoView: off the screen, yet MuPDF bakes it
    square.update();

    return doc.saveToBuffer('').asUint8Array().slice();
}

/**
 * A one-page PDF whose blue square annotation (flags 0) is tied by /OC to
 * optional content: one group switched on or off in the default view, or
 * a membership dictionary (OCMD) over two groups, one on and one off.
 *
 * @param {(doc: any, on: any, off: any) => any} membership what /OC points to
 * @returns {Uint8Array}
 */
function annotationOnLayer(membership) {
    const doc = new mupdf.PDFDocument();
    doc.insertPage(-1, doc.addPage([0, 0, 595, 842], 0, doc.newDictionary(), ''));
    const on = doc.addObject({ Type: doc.newName('OCG'), Name: 'Visible' });
    const off = doc.addObject({ Type: doc.newName('OCG'), Name: 'Masque' });
    const ocgs = doc.newArray();
    ocgs.push(on);
    ocgs.push(off);
    const hidden = doc.newArray();
    hidden.push(off);
    const view = doc.newDictionary();
    view.put('OFF', hidden);
    const ocProperties = doc.newDictionary();
    ocProperties.put('OCGs', ocgs);
    ocProperties.put('D', view);
    doc.getTrailer().get('Root').put('OCProperties', ocProperties);

    const square = doc.loadPage(0).createAnnotation('Square');
    square.setRect([100, 100, 300, 200]);
    square.setColor([0, 0, 1]);
    square.setInteriorColor([0, 0, 1]);
    square.update();
    square.getObject().put('OC', membership(doc, on, off));

    return doc.saveToBuffer('').asUint8Array().slice();
}

/**
 * An OCMD over both groups of annotationOnLayer(), with a policy.
 *
 * @param {string} policy
 * @returns {(doc: any, on: any, off: any) => any}
 */
function membershipOf(policy) {
    return (doc, on, off) => {
        const groups = doc.newArray();
        groups.push(on);
        groups.push(off);
        const ocmd = doc.newDictionary();
        ocmd.put('Type', doc.newName('OCMD'));
        ocmd.put('OCGs', groups);
        ocmd.put('P', doc.newName(policy));
        return doc.addObject(ocmd);
    };
}

/**
 * A one-page PDF that acts as well as shows (#1955): a text field filled
 * with « Lucie Renard » whose keystroke script would rewrite it, a link
 * whose action is a script, an action when the page opens, and in the
 * catalog an opening script, a closing one, a document-level script, an
 * attached-files tree and the form itself. Every script would set the
 * field to « PIRATE » or raise an alert, were it ever run.
 *
 * @returns {Uint8Array}
 */
function actingPdf() {
    const doc = new mupdf.PDFDocument();
    const script = (/** @type {string} */ source) => doc.addObject({ S: doc.newName('JavaScript'), JS: source });
    const helvetica = doc.addObject({
        Type: doc.newName('Font'), Subtype: doc.newName('Type1'), BaseFont: doc.newName('Helvetica'),
    });
    doc.insertPage(-1, doc.addPage([0, 0, 595, 842], 0, doc.newDictionary(), ''));
    const page = doc.findPage(0);
    const field = doc.addObject({
        Type: doc.newName('Annot'), Subtype: doc.newName('Widget'), FT: doc.newName('Tx'), T: 'nom',
        V: 'Lucie Renard', Rect: [100, 600, 400, 630], DA: '/Helv 14 Tf 0 0 1 rg', F: 4, P: page,
        AA: { K: script("event.value = 'PIRATE';") },
    });
    const link = doc.addObject({
        Type: doc.newName('Annot'), Subtype: doc.newName('Link'), Rect: [100, 100, 200, 120],
        A: script("app.alert('lien');"),
    });
    page.put('Annots', [field, link]);
    page.put('AA', { O: script("app.alert('page');") });
    const root = doc.getTrailer().get('Root');
    root.put('AcroForm', { Fields: [field], NeedAppearances: true, DR: { Font: { Helv: helvetica } } });
    root.put('OpenAction', script("this.getField('nom').value = 'PIRATE';"));
    root.put('AA', { WC: script("app.alert('fermeture');") });
    root.put('Names', {
        JavaScript: doc.addObject({ Names: ['init', script("this.getField('nom').value = 'PIRATE';")] }),
        EmbeddedFiles: doc.addObject({ Names: [] }),
    });

    return doc.saveToBuffer('').asUint8Array().slice();
}

/**
 * A one-page PDF of the given media box.
 *
 * @param {number[]} box
 * @returns {Uint8Array}
 */
function pageOf(box) {
    const doc = new mupdf.PDFDocument();
    doc.insertPage(-1, doc.addPage(box, 0, doc.newDictionary(), ''));

    return doc.saveToBuffer('').asUint8Array().slice();
}

/**
 * A one-page PDF carrying that many small text annotations.
 *
 * @param {number} count
 * @returns {Uint8Array}
 */
function annotated(count) {
    const doc = new mupdf.PDFDocument();
    doc.insertPage(-1, doc.addPage([0, 0, 595, 842], 0, doc.newDictionary(), ''));
    const page = doc.findPage(0);
    const annots = doc.newArray();
    for (let i = 0; i < count; i++) {
        annots.push(doc.addObject({
            Type: doc.newName('Annot'), Subtype: doc.newName('Square'), Rect: [10, 10, 20, 20], F: 4,
        }));
    }
    page.put('Annots', annots);

    return doc.saveToBuffer('').asUint8Array().slice();
}

/** The refusal of a file beyond the limits, as the manager reads it. */
function beyondLimits() {
    return /dépasse ce que votre navigateur prépare pour un contrat : 100 pages au plus, de 3 m de côté au plus/;
}

/**
 * The colour of one pixel of the first page, as a viewer shows it
 * (`extras`: annotations drawn) or as its content alone draws it.
 *
 * @param {Uint8Array} bytes
 * @param {number} x
 * @param {number} y
 * @param {boolean} extras
 * @returns {number[]}
 */
function pixel(bytes, x, y, extras) {
    const doc = mupdf.Document.openDocument(bytes, 'application/pdf');
    const pixmap = doc.loadPage(0).toPixmap(mupdf.Matrix.identity, mupdf.ColorSpace.DeviceRGB, false, extras);
    const at = y * pixmap.getStride() + x * pixmap.getNumberOfComponents();
    const pixels = pixmap.getPixels();

    return [pixels[at], pixels[at + 1], pixels[at + 2]];
}

/** @param {Uint8Array} bytes */
function opened(bytes) {
    return mupdf.Document.openDocument(bytes, 'application/pdf').asPDF();
}

describe('pdf-flatten-worker.js', () => {
    it('loads MuPDF.js from the directory its policy allows, never from a message', () => {
        expect(MUPDF_URL).toBe('/assets/vendor/mupdf/mupdf.js');
    });

    it('cannot run a PDF\'s JavaScript: the library has no engine for it, and the worker switches it off anyway', () => {
        // The build Artifact publishes carries no JavaScript engine: were
        // a version to bring one, this fails and the disableJS() calls
        // below are what keep it off (#1955).
        expect(new mupdf.PDFDocument().isJSSupported()).toBe(false);

        /** @type {string[]} */
        const calls = [];
        const disable = mupdf.PDFDocument.prototype.disableJS;
        const load = mupdf.PDFDocument.prototype.loadPage;
        mupdf.PDFDocument.prototype.disableJS = function () {
            calls.push('disableJS');
            return disable.call(this);
        };
        mupdf.PDFDocument.prototype.loadPage = function (/** @type {number} */ index) {
            calls.push('loadPage');
            return load.call(this, index);
        };
        try {
            flattenPdf(mupdf, actingPdf());
        } finally {
            mupdf.PDFDocument.prototype.disableJS = disable;
            mupdf.PDFDocument.prototype.loadPage = load;
        }

        // The original, then the result re-opened for its check: switched
        // off each time before a page is read.
        expect(calls[0]).toBe('disableJS');
        expect(calls.filter((call) => call === 'disableJS')).toHaveLength(2);
        const second = calls.indexOf('disableJS', 1);
        expect(calls.slice(1, second).every((call) => call === 'loadPage')).toBe(true);
        expect(calls[second + 1]).toBe('loadPage');
    });

    it('draws a filled field into the page and keeps nothing that acts: no script, form, action or link', () => {
        const source = actingPdf();

        const result = flattenPdf(mupdf, source);
        const doc = opened(result.pdf);
        const root = doc.getTrailer().get('Root');
        const page = doc.findPage(0);

        // What the screen showed is in the page; what would have rewritten it never ran.
        const text = mupdf.Document.openDocument(result.pdf, 'application/pdf').loadPage(0).toStructuredText().asText();
        expect(text).toContain('Lucie Renard');
        expect(text).not.toContain('PIRATE');
        for (const key of ['OpenAction', 'AA', 'AcroForm', 'JavaScript']) {
            expect(root.get(key).isNull(), `the catalog's ${key}`).toBe(true);
        }
        expect(root.get('Names').isNull() || root.get('Names').get('JavaScript').isNull()).toBe(true);
        expect(root.get('Names').isNull() || root.get('Names').get('EmbeddedFiles').isNull()).toBe(true);
        expect(page.get('AA').isNull()).toBe(true);
        expect(page.get('Annots').isNull()).toBe(true);
        expect(doc.loadPage(0).getWidgets()).toHaveLength(0);
        // The original is the caller's, untouched.
        expect(opened(source).getTrailer().get('Root').get('OpenAction').isNull()).toBe(false);
    });

    it('holds the limits the server holds too: pages, page size, bytes', () => {
        // The same as CountersignedContract::MAX_PAGES and MAX_PAGE_SIDE_MM (3000 mm).
        expect(MAX_PAGES).toBe(100);
        expect(MAX_PAGE_SIDE).toBe(Math.round(3000 / 25.4 * 72));
        expect(MAX_ORIGINAL_BYTES).toBe(15 * 1024 * 1024);
        expect(MAX_ANNOTATIONS).toBe(2000);
    });

    it('takes a real contract\'s length, and refuses a document beyond the pages a contract can have', () => {
        expect(flattenPdf(mupdf, fixture({ pages: MAX_PAGES })).pages).toBe(MAX_PAGES);

        expect(() => flattenPdf(mupdf, fixture({ pages: MAX_PAGES + 1 }))).toThrow(beyondLimits());
    });

    it('refuses a page beyond 3 m of side, before drawing anything', () => {
        expect(() => flattenPdf(mupdf, pageOf([0, 0, MAX_PAGE_SIDE + 10, 595]))).toThrow(beyondLimits());
        expect(flattenPdf(mupdf, pageOf([0, 0, 3370, 2384])).pages).toBe(1); // A0, landscape
    });

    it('refuses more annotations than any signed contract carries', () => {
        expect(() => flattenPdf(mupdf, annotated(MAX_ANNOTATIONS + 1))).toThrow(beyondLimits());
        expect(flattenPdf(mupdf, annotated(50)).pages).toBe(1);
    });

    it('refuses an original heavier than the server takes, without opening it', () => {
        const heavy = new Uint8Array(MAX_ORIGINAL_BYTES + 1);

        expect(() => flattenPdf(mupdf, heavy)).toThrow(beyondLimits());
    });

    it('keeps nothing that acts in a document re-drawn for its layers either', () => {
        const result = flattenPdf(mupdf, fixture({ layer: true }));
        const doc = opened(result.pdf);

        expect(doc.getTrailer().get('Root').get('AcroForm').isNull()).toBe(true);
        expect(doc.findPage(0).get('Annots').isNull()).toBe(true);
    });

    it('draws an annotation into the page, which then carries none', () => {
        const source = fixture();
        expect(pixel(source, 200, 150, false)).toEqual(WHITE);
        expect(pixel(source, 200, 150, true)).toEqual(BLUE);

        const result = flattenPdf(mupdf, source);

        expect(result.pages).toBe(1);
        expect(pixel(result.pdf, 200, 150, false)).toEqual(BLUE);
        expect(opened(result.pdf).loadPage(0).getAnnotations()).toHaveLength(0);
    });

    it('leaves out an annotation the screen does not show', () => {
        const source = fixture({ hidden: true });
        expect(pixel(source, 200, 150, true)).toEqual(WHITE);

        const result = flattenPdf(mupdf, source);

        expect(pixel(result.pdf, 200, 150, false)).toEqual(WHITE);
    });

    it('re-draws a document with layers as its default view shows it, without the layers', () => {
        const source = fixture({ layer: true });
        expect(pixel(source, 200, 650, true)).toEqual(WHITE);

        const result = flattenPdf(mupdf, source);
        const doc = opened(result.pdf);

        // Without its catalog, as FPDI imports it, the hidden layer is not in the page.
        expect(doc.getTrailer().get('Root').get('OCProperties').isNull()).toBe(true);
        expect(pixel(result.pdf, 200, 650, false)).toEqual(WHITE);
        expect(pixel(result.pdf, 200, 150, false)).toEqual(BLUE);
    });

    it('leaves out an annotation tied to a layer the default view hides, and keeps one on a visible layer', () => {
        const hidden = annotationOnLayer((doc, on, off) => off);
        const shown = annotationOnLayer((doc, on) => on);
        expect(pixel(hidden, 200, 150, true)).toEqual(WHITE);
        expect(pixel(shown, 200, 150, true)).toEqual(BLUE);

        expect(pixel(flattenPdf(mupdf, hidden).pdf, 200, 150, false)).toEqual(WHITE);
        expect(pixel(flattenPdf(mupdf, shown).pdf, 200, 150, false)).toEqual(BLUE);
    });

    // MuPDF's own renderer ignores an OCMD's policy on an annotation and
    // shows it; the expectations are the policy's meaning in ISO 32000-1,
    // section 8.11.2.2 (membership dictionaries) — one group on, one off.
    it('reads a membership dictionary\'s policy over its groups, as the standard does', () => {
        for (const [policy, colour] of [['AllOn', WHITE], ['AnyOn', BLUE], ['AnyOff', BLUE], ['AllOff', WHITE]]) {
            const source = annotationOnLayer(membershipOf(policy));
            expect(pixel(flattenPdf(mupdf, source).pdf, 200, 150, false), policy).toEqual(colour);
        }
    });

    // The policy is a name the renter's PDF chooses: one an object inherits
    // must not stand for a policy, nor show a hidden layer's annotation.
    it('reads an unknown policy as the default, whatever name the PDF gives it', () => {
        for (const policy of ['constructor', 'toString', '__proto__', 'hasOwnProperty', 'Nonsense']) {
            const source = annotationOnLayer((doc, _on, off) => {
                const groups = doc.newArray();
                groups.push(off);
                const ocmd = doc.newDictionary();
                ocmd.put('Type', doc.newName('OCMD'));
                ocmd.put('OCGs', groups);
                ocmd.put('P', doc.newName(policy));
                return doc.addObject(ocmd);
            });
            expect(pixel(flattenPdf(mupdf, source).pdf, 200, 150, false), policy).toEqual(WHITE);
        }
    });

    // An entry that names no group — null, a dictionary written inline, a
    // reference to an object gone — is ignored, never counted as on.
    it('ignores the entries of a membership dictionary that name no group', () => {
        /** @type {[string, (doc: any) => any][]} */
        const ignorable = [
            ['null', (doc) => doc.newNull()],
            ['inline', (doc) => {
                const group = doc.newDictionary();
                group.put('Type', doc.newName('OCG'));
                return group;
            }],
            ['gone', (doc) => {
                const gone = doc.addObject(doc.newDictionary());
                doc.deleteObject(gone);
                return gone;
            }],
        ];
        for (const [name, entry] of ignorable) {
            for (const [policy, colour] of [['AnyOn', WHITE], ['AllOff', BLUE]]) {
                const source = annotationOnLayer((doc, _on, off) => {
                    const groups = doc.newArray();
                    groups.push(entry(doc));
                    groups.push(off);
                    const ocmd = doc.newDictionary();
                    ocmd.put('Type', doc.newName('OCMD'));
                    ocmd.put('OCGs', groups);
                    ocmd.put('P', doc.newName(policy));
                    return doc.addObject(ocmd);
                });
                expect(pixel(flattenPdf(mupdf, source).pdf, 200, 150, false), name + ' ' + policy).toEqual(colour);
            }
        }
    });

    it('refuses a visibility expression rather than guess it, in a sentence for the manager', () => {
        const source = annotationOnLayer((doc, on) => {
            const expression = doc.newArray();
            expression.push(doc.newName('Not'));
            expression.push(on);
            const ocmd = doc.newDictionary();
            ocmd.put('Type', doc.newName('OCMD'));
            ocmd.put('VE', expression);
            return doc.addObject(ocmd);
        });

        expect(() => flattenPdf(mupdf, source)).toThrow(/règle de calques/);
        try {
            flattenPdf(mupdf, source);
        } catch (e) {
            expect(e.refusal).toBe(true);
        }
    });

    it('keeps every page at its size, and saves what FPDI\'s free parser reads', () => {
        const result = flattenPdf(mupdf, fixture({ pages: 2 }));
        const doc = opened(result.pdf);

        expect(result.pages).toBe(2);
        expect(doc.loadPage(0).getBounds()).toEqual([0, 0, 595, 842]);
        expect(doc.loadPage(1).getBounds()).toEqual([0, 0, 842, 595]);
        const text = new TextDecoder('latin1').decode(result.pdf);
        expect(text.startsWith('%PDF-')).toBe(true);
        expect(text).not.toContain('/ObjStm');
        expect(text).not.toContain('/XRef');
    });

    it('says each stage it reaches', () => {
        const stages = [];
        flattenPdf(mupdf, fixture(), (stage) => stages.push(stage));

        expect(stages).toEqual(['flattening', 'saving', 'checking']);
    });

    it('fails on what is not a PDF without wording MuPDF\'s error for the manager', () => {
        let error = null;
        try {
            flattenPdf(mupdf, new TextEncoder().encode('ceci n\'est pas un PDF'));
        } catch (e) {
            error = e;
        }

        expect(error).not.toBeNull();
        // MuPDF's own error is English and technical: never marked for the manager.
        expect(error.refusal).toBeUndefined();
    });
});
