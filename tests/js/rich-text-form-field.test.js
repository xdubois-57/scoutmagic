// Isolated JavaScript unit test — jsdom DOM only. No PHP server, no MySQL,
// no network. Exercises the REAL public/assets/js/rich-text-form-field.js
// (imported below, never reimplemented) — the only file in the rich-text
// family that exports its logic as an ES module rather than hiding it in an
// IIFE, so the placeholder round-trip can be tested directly.
//
// That round-trip is the whole reason the file exists: a contenteditable
// surface will happily split `{{ prix_total }}` across elements as it is
// edited, turning a keyword into something that reads fine to a human and
// substitutes to nothing on the server — noticed only once a contract goes
// out with visible braces in it. Chips make a placeholder one indivisible
// character; toStoredHtml() turns them back into source. Both halves are
// pinned here.
//
// rich-text-link.js is imported for its side effect, as base.html.twig
// loads it on every page: since issue #306 the toolbar is its job, and a
// stub would assert against the stub.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import '../../public/assets/js/rich-text-link.js';
import {
    chipHtml,
    chipify,
    insertKeyword,
    keywordOf,
    showVariableImages,
    toStoredHtml,
    wireField,
} from '../../public/assets/js/rich-text-form-field.js';

const KEYWORDS = ['prix_total', 'nom_locataire'];

/**
 * One `.rich-text-form-field` block as partials/rich_text_field.html.twig
 * renders it: a server-filled hidden input, an aria-hidden surface, and the
 * form around them.
 *
 * @param {string} value the stored HTML the server rendered into BOTH the
 *                       surface and the hidden input, as the partial does
 * @returns {HTMLElement} the block root
 */
function buildField(value) {
    document.body.innerHTML = `
        <form>
            <div class="rich-text-form-field" data-keywords='${JSON.stringify(KEYWORDS)}'>
                <button type="button" data-command="bold">B</button>
                <button type="button" data-insert-keyword="prix_total">Prix total</button>
                <div class="rich-text-form-surface" aria-hidden="true">${value}</div>
                <input type="hidden" class="rich-text-form-value" value="${value}">
            </div>
        </form>
    `;
    const root = /** @type {HTMLElement} */ (document.querySelector('.rich-text-form-field'));
    wireField(root);
    return root;
}

function surface() {
    return /** @type {HTMLElement} */ (document.querySelector('.rich-text-form-surface'));
}

function input() {
    return /** @type {HTMLInputElement} */ (document.querySelector('.rich-text-form-value'));
}

/**
 * Pretend the caret is nowhere in the document. jsdom's focus() on a
 * contenteditable leaves a selection inside it, which a real browser only
 * does once the author has actually clicked there — so which branch of
 * insertKeyword() runs is stated by the test rather than inherited from
 * jsdom's focus behaviour.
 */
function caretNowhere() {
    vi.spyOn(window, 'getSelection').mockReturnValue(/** @type {any} */ ({ rangeCount: 0 }));
}

/**
 * Pretend the caret sits inside `node`.
 *
 * @param {Node} node
 */
function caretIn(node) {
    const range = document.createRange();
    range.selectNodeContents(node);
    vi.spyOn(window, 'getSelection').mockReturnValue(/** @type {any} */ ({
        rangeCount: 1,
        getRangeAt: () => range,
    }));
}

beforeEach(() => {
    vi.restoreAllMocks();
    document.body.innerHTML = '';
    // jsdom implements no editing commands at all — every execCommand call
    // in this file is a browser-side effect this suite does not own.
    document.execCommand = vi.fn(() => true);
    window.ScoutMagicToast = { show: vi.fn() };
    window.ScoutMagicConfirm = { prompt: vi.fn(() => Promise.resolve(null)) };
});

describe('rich-text-form-field.js: keywordOf()', () => {
    it('reads the keyword off a chip', () => {
        const div = document.createElement('div');
        div.innerHTML = chipHtml('prix_total');
        expect(keywordOf(div.firstElementChild)).toBe('prix_total');
    });

    it('answers null for an ordinary element, a text node and nothing at all', () => {
        expect(keywordOf(document.createElement('span'))).toBeNull();
        expect(keywordOf(/** @type {any} */ (document.createTextNode('prix_total')))).toBeNull();
        expect(keywordOf(/** @type {any} */ (null))).toBeNull();
    });
});

describe('rich-text-form-field.js: chipHtml()', () => {
    it('marks the chip uneditable — the attribute that makes it one character', () => {
        expect(chipHtml('prix_total')).toContain('contenteditable="false"');
    });

    it('shows the placeholder itself, so what the author sees is what is substituted', () => {
        const div = document.createElement('div');
        div.innerHTML = chipHtml('prix_total');
        expect(div.textContent).toBe('{{ prix_total }}');
    });

    it('strips quotes and angle brackets out of the keyword it writes into the attribute', () => {
        expect(chipHtml('a"b<c>&d')).toContain('data-keyword="abcd"');
    });
});

/**
 * A detached element already holding `source`, as the server renders the
 * surface — chipify() rewrites text in place, it never parses markup.
 *
 * @param {string} source
 * @returns {HTMLElement}
 */
function painted(source) {
    const div = document.createElement('div');
    div.innerHTML = source;
    chipify(div, KEYWORDS);

    return div;
}

describe('rich-text-form-field.js: chipify() — stored source to chips', () => {
    it('turns every known placeholder into a chip', () => {
        const div = painted('<p>Bonjour {{ nom_locataire }}, total {{ prix_total }}.</p>');
        expect(div.querySelectorAll('[data-keyword]')).toHaveLength(2);
    });

    it('tolerates missing and extra spacing inside the braces', () => {
        expect(painted('{{prix_total}} et {{   prix_total   }}').querySelectorAll('[data-keyword]'))
            .toHaveLength(2);
    });

    it('leaves something that only LOOKS like a placeholder as plain text on purpose', () => {
        // Dressing an unknown keyword up as a chip would hide a mistake the
        // author has to see and fix.
        expect(painted('<p>{{ prix_totale }}</p>').innerHTML).toBe('<p>{{ prix_totale }}</p>');
    });

    it('keeps the text around a placeholder exactly where it was', () => {
        expect(painted('<p>Avant {{ prix_total }} après</p>').textContent)
            .toBe('Avant {{ prix_total }} après');
    });

    it('never nests a chip inside a chip when it runs twice', () => {
        const div = painted('{{ prix_total }}');
        chipify(div, KEYWORDS);
        expect(div.querySelectorAll('[data-keyword]')).toHaveLength(1);
    });

    it('rewrites text without re-parsing markup — an author\'s « < » stays text', () => {
        // The value the server rendered is already in the DOM; reading it
        // back out as markup to write it in again would reinterpret it.
        const div = painted('<p>1 &lt; 2 {{ prix_total }}</p>');
        expect(div.textContent).toBe('1 < 2 {{ prix_total }}');
        expect(div.querySelectorAll('[data-keyword]')).toHaveLength(1);
    });
});

describe('rich-text-form-field.js: toStoredHtml() — chips back to source', () => {
    it('writes each chip back as its normalised {{ keyword }}', () => {
        const div = document.createElement('div');
        div.innerHTML = 'Total : ' + chipHtml('prix_total');
        // In a paragraph: loose text is put in one by the canonical form
        // (issue #844), as the toolbar's Paragraph button would.
        expect(toStoredHtml(div)).toBe('<p>Total : {{ prix_total }}</p>');
    });

    it('normalises a placeholder typed by hand with stray spacing', () => {
        const div = document.createElement('div');
        div.innerHTML = '<p>{{prix_total}} · {{   nom_locataire   }}</p>';
        expect(toStoredHtml(div)).toBe('<p>{{ prix_total }} · {{ nom_locataire }}</p>');
    });

    it('never disturbs the visible surface it reads — it works on a clone', () => {
        const div = document.createElement('div');
        div.innerHTML = chipHtml('prix_total');
        toStoredHtml(div);
        expect(div.querySelectorAll('[data-keyword]')).toHaveLength(1);
    });

    it('round-trips: source → editor → source is the identity', () => {
        // Canonical source (issue #844): the identity holds for what the
        // editor writes, which is <strong> rather than a browser's <b>.
        const source = '<p>Bonjour <strong>{{ nom_locataire }}</strong>, total {{ prix_total }}.</p>';
        expect(toStoredHtml(painted(source))).toBe(source);
    });
});

describe('rich-text-form-field.js: wireField()', () => {
    it('paints the stored value as chips and hands the surface over to the author', () => {
        buildField('Bonjour {{ nom_locataire }}.');

        expect(surface().querySelectorAll('[data-keyword]')).toHaveLength(1);
        expect(surface().getAttribute('contenteditable')).toBe('true');
        // aria-hidden marks "not wired yet"; leaving it on would hide the
        // whole editor from a screen reader.
        expect(surface().hasAttribute('aria-hidden')).toBe(false);
    });

    it('leaves the block alone when its surface or hidden input is missing', () => {
        document.body.innerHTML = '<div class="rich-text-form-field"><div class="rich-text-form-surface"></div></div>';
        const root = /** @type {HTMLElement} */ (document.querySelector('.rich-text-form-field'));
        expect(() => wireField(root)).not.toThrow();
        expect(surface().getAttribute('contenteditable')).toBeNull();
    });

    it('survives a malformed data-keywords rather than refusing to wire', () => {
        document.body.innerHTML = `
            <div class="rich-text-form-field" data-keywords="{pas du json">
                <div class="rich-text-form-surface">{{ prix_total }}</div>
                <input type="hidden" class="rich-text-form-value" value="{{ prix_total }}">
            </div>
        `;
        wireField(/** @type {HTMLElement} */ (document.querySelector('.rich-text-form-field')));

        expect(surface().getAttribute('contenteditable')).toBe('true');
        // No known keywords: the placeholder stays plain text.
        expect(surface().querySelectorAll('[data-keyword]')).toHaveLength(0);
    });

    it('keeps the hidden input in step on input and on blur', () => {
        buildField('');

        surface().innerHTML = 'Total ' + chipHtml('prix_total');
        surface().dispatchEvent(new Event('input'));
        expect(input().value).toBe('<p>Total {{ prix_total }}</p>');

        surface().innerHTML = 'Rien';
        surface().dispatchEvent(new Event('blur'));
        expect(input().value).toBe('<p>Rien</p>');
    });

    it('syncs on submit — an author who inserts a chip and hits Enter never fires blur', () => {
        buildField('');

        surface().innerHTML = chipHtml('nom_locataire');
        // No input/blur event at all: submit is the last guarantee.
        expect(input().value).toBe('');

        const form = document.querySelector('form');
        form.addEventListener('submit', (e) => e.preventDefault());
        form.dispatchEvent(new Event('submit', { cancelable: true }));

        expect(input().value).toBe('<p>{{ nom_locataire }}</p>');
    });

    it('inserts a chip from the toolbar and syncs the hidden input in one go', () => {
        buildField('');
        caretNowhere();

        document.querySelector('[data-insert-keyword]').dispatchEvent(new Event('click'));

        expect(surface().querySelectorAll('[data-keyword]')).toHaveLength(1);
        expect(input().value).toContain('{{ prix_total }}');
    });

    it('runs a plain toolbar command against the surface and syncs afterwards', () => {
        buildField('Texte');

        document.querySelector('[data-command="bold"]').dispatchEvent(new Event('click'));

        expect(document.execCommand).toHaveBeenCalledWith('bold', false, null);
        expect(input().value).toBe('<p>Texte</p>');
    });
});

describe('rich-text-form-field.js: paste (issue #844)', () => {
    it('opens the stored value in the canonical form, chips included', () => {
        buildField('<b>Prix</b> {{ prix_total }}');

        expect(surface().querySelector('strong')?.textContent).toBe('Prix');
        expect(surface().querySelectorAll('[data-keyword]')).toHaveLength(1);
    });

    it('pastes canonical HTML whose placeholders are chips before they land, and syncs', async () => {
        buildField('');
        // No insertHTML: the paste falls back to inserting the nodes itself.
        document.execCommand = vi.fn(() => false);

        const html = '<p style="color:red"><span style="font-weight:700">Total</span> {{ prix_total }}</p><p>{{ inconnu }}</p>';
        const event = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', {
            value: { types: ['text/html'], getData: () => '' },
        });
        surface().dispatchEvent(event);
        // What the browser's own paste leaves in the bin (rich-text-link.js).
        /** @type {HTMLElement} */ (surface().nextElementSibling).innerHTML = html;
        await new Promise((r) => setTimeout(r, 0));
        expect(surface().querySelector('strong')?.textContent).toBe('Total');
        expect(surface().querySelectorAll('[data-keyword="prix_total"]')).toHaveLength(1);
        // Only the closed list becomes a chip, as with a stored value.
        expect(surface().querySelectorAll('[data-keyword]')).toHaveLength(1);
        expect(input().value).toBe('<p><strong>Total</strong> {{ prix_total }}</p><p>{{ inconnu }}</p>');
    });
});

describe('rich-text-form-field.js: insertKeyword()', () => {
    it('appends at the end when the caret is not in the surface', () => {
        buildField('Début.');
        // The chip goes to the end rather than into whatever element the
        // caret happens to sit in elsewhere on the page.
        caretNowhere();

        insertKeyword(surface(), 'prix_total');

        expect(surface().textContent).toContain('Début.');
        expect(surface().lastElementChild.getAttribute('data-keyword')).toBe('prix_total');
        expect(document.execCommand).not.toHaveBeenCalled();
    });

    it('appends at the end when the caret sits in some OTHER element', () => {
        buildField('Début.');
        caretIn(document.querySelector('form'));

        insertKeyword(surface(), 'prix_total');

        expect(surface().lastElementChild.getAttribute('data-keyword')).toBe('prix_total');
    });

    it('announces itself with an input event so the hidden input catches up', () => {
        buildField('');
        caretNowhere();
        const seen = vi.fn();
        surface().addEventListener('input', seen);

        insertKeyword(surface(), 'prix_total');

        expect(seen).toHaveBeenCalled();
    });

    it('goes through execCommand when the caret IS inside the surface', () => {
        buildField('Texte');
        caretIn(surface());

        insertKeyword(surface(), 'nom_locataire');

        expect(document.execCommand)
            .toHaveBeenCalledWith('insertHTML', false, expect.stringContaining('nom_locataire'));
        // The caret's own position decides where it lands — nothing is
        // appended behind the author's back.
        expect(surface().querySelectorAll('[data-keyword]')).toHaveLength(0);
    });
});

describe('rich-text-form-field.js: DOMContentLoaded wiring', () => {
    it('wires every block on the page once the document is ready', async () => {
        document.body.innerHTML = `
            <div class="rich-text-form-field" data-keywords='["prix_total"]'>
                <div class="rich-text-form-surface" aria-hidden="true">{{ prix_total }}</div>
                <input type="hidden" class="rich-text-form-value" value="{{ prix_total }}">
            </div>
            <div class="rich-text-form-field" data-keywords='["prix_total"]'>
                <div class="rich-text-form-surface" aria-hidden="true">Rien</div>
                <input type="hidden" class="rich-text-form-value" value="Rien">
            </div>
        `;
        vi.resetModules();
        await import('../../public/assets/js/rich-text-form-field.js');
        document.dispatchEvent(new Event('DOMContentLoaded'));

        const surfaces = document.querySelectorAll('.rich-text-form-surface');
        expect(surfaces[0].getAttribute('contenteditable')).toBe('true');
        expect(surfaces[0].querySelectorAll('[data-keyword]')).toHaveLength(1);
        expect(surfaces[1].getAttribute('contenteditable')).toBe('true');
    });
});

// Issue #306: the toolbar is the shared toolbox's now.
describe('rich-text-form-field.js: the shared toolbar (issue #306)', () => {
    it('gives formatBlock its heading through the shared wiring', () => {
        document.body.innerHTML = `
            <form>
                <div class="rich-text-form-field" data-keywords='["prix_total"]'>
                    <button type="button" data-command="formatBlock" data-value="h2">H2</button>
                    <div class="rich-text-form-surface" aria-hidden="true">Texte</div>
                    <input type="hidden" class="rich-text-form-value" value="Texte">
                </div>
            </form>
        `;
        wireField(/** @type {HTMLElement} */ (document.querySelector('.rich-text-form-field')));

        document.querySelector('[data-command="formatBlock"]').dispatchEvent(new Event('click'));

        expect(document.execCommand).toHaveBeenCalledWith('formatBlock', false, '<h2>');
    });
});

// Issue #1630: an image whose source is a merge variable — the ticket QR of
// a mail-merge draft — showed as a broken image in the editor.
describe('rich-text-form-field.js: images whose source is a variable (issue #1630)', () => {
    const DRAFT = '<p>Voici votre billet :</p>'
        + '<p><img src="{{QR du billet}}" alt="QR du billet" width="200" height="200"></p>';

    /**
     * The block with `value` in its surface; the hidden input is filled by
     * property, since the value holds quotes.
     *
     * @param {string} value
     */
    function buildDraft(value) {
        document.body.innerHTML = `
            <form>
                <div class="rich-text-form-field" data-keywords='[]'>
                    <div class="rich-text-form-surface" aria-hidden="true">${value}</div>
                    <input type="hidden" class="rich-text-form-value">
                </div>
            </form>
        `;
        input().value = value;
        wireField(/** @type {HTMLElement} */ (document.querySelector('.rich-text-form-field')));
    }

    it('shows a sample in place of the variable, at the size the text asks for', () => {
        buildDraft(DRAFT);

        const image = /** @type {HTMLImageElement} */ (surface().querySelector('img'));
        expect(image.getAttribute('src')).toMatch(/^data:image\/svg\+xml/);
        expect(decodeURIComponent(image.getAttribute('src') || '')).toContain('remplacé pour chaque destinataire');
        expect(image.getAttribute('alt')).toBe('Exemple — QR du billet');
        expect(image.getAttribute('width')).toBe('200');
        expect(image.getAttribute('height')).toBe('200');
        expect(image.getAttribute('data-variable-src')).toBe('{{QR du billet}}');
    });

    it('stores the variable, never the sample', () => {
        buildDraft(DRAFT);

        const stored = toStoredHtml(surface());
        expect(stored).toContain('src="{{QR du billet}}"');
        expect(stored).toContain('alt="QR du billet"');
        expect(stored).not.toContain('data:');
        expect(stored).not.toContain('data-variable');
    });

    it('leaves a draft opened and saved untouched, byte for byte', () => {
        buildDraft(DRAFT);

        surface().dispatchEvent(new Event('blur'));

        expect(input().value).toBe(DRAFT);
    });

    it('keeps an image without alt without one', () => {
        const value = '<p><img src="{{QR de paiement}}"></p>';
        buildDraft(value);

        expect(surface().querySelector('img')?.getAttribute('alt')).toBe('Exemple — QR de paiement');
        expect(toStoredHtml(surface())).toBe(value);
    });

    it('leaves an image with an ordinary address alone', () => {
        const value = '<p><img src="/files/3" alt="Camp"></p>';
        buildDraft(value);

        const image = surface().querySelector('img');
        expect(image?.getAttribute('src')).toBe('/files/3');
        expect(image?.getAttribute('alt')).toBe('Camp');
        expect(image?.hasAttribute('data-variable-src')).toBe(false);
        expect(toStoredHtml(surface())).toBe(value);
    });

    it('does not take a source that merely contains braces for a variable', () => {
        const holder = document.createElement('div');
        holder.innerHTML = '<img src="/x/{{a}}.png"><img src="{{a}}{{b}}"><img src="{{a&quot;}}">';

        showVariableImages(holder);

        expect(holder.querySelectorAll('[data-variable-src]')).toHaveLength(0);
    });

    it('is idempotent', () => {
        buildDraft(DRAFT);
        const before = surface().innerHTML;

        showVariableImages(surface());

        expect(surface().innerHTML).toBe(before);
    });

    it('shows the sample again for an image cut and pasted inside the text', async () => {
        buildDraft('<p>x</p>');
        document.execCommand = vi.fn(() => false);
        const sample = /** @type {HTMLImageElement} */ (document.createElement('img'));
        sample.setAttribute('src', 'data:image/svg+xml,x');
        sample.setAttribute('alt', 'Exemple — QR du billet');
        sample.setAttribute('data-variable-src', '{{QR du billet}}');
        sample.setAttribute('data-variable-alt', 'QR du billet');

        const event = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', {
            value: { types: ['text/html'], getData: () => '' },
        });
        surface().dispatchEvent(event);
        /** @type {HTMLElement} */ (surface().nextElementSibling).replaceChildren(sample);
        await new Promise((r) => setTimeout(r, 0));

        const pasted = surface().querySelector('img[data-variable-src]');
        expect(pasted?.getAttribute('src')).toMatch(/^data:image\/svg\+xml;charset=utf-8,/);
        expect(input().value).toContain('<img src="{{QR du billet}}" alt="QR du billet">');
    });
});
