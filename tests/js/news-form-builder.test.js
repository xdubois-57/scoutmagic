// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP server,
// no MySQL, no network. Exercises the REAL implementation in
// public/assets/js/news-form-builder.js (imported below, never
// reimplemented here) via the namespaced
// `globalThis.ScoutMagicNewsFormBuilderInternals` test seam that file
// exposes for exactly this purpose — see the comment at the bottom of it.
//
// The focus is the client-side HTML sanitizer. Per that file's own comment
// it is a mirror of Core\Security\HtmlSanitizer's allowlist, and it exists
// because the rich-text editor round-trips whatever contenteditable
// produces (paste, drag-drop) straight back into innerHTML on every
// re-render, closing a DOM-to-DOM loop the server-side pass alone does not
// see. A regression here is a stored-XSS path, so the cases below are
// written as an allowlist specification rather than as a tour of the
// implementation.
import { beforeEach, describe, expect, it, vi } from 'vitest';
// The real site-wide toolboxes, loaded by base.html.twig before every page
// script — same order here (static side-effect imports run in order).
import '../../public/assets/js/api.js';
import '../../public/assets/js/toast.js';
import '../../public/assets/js/ai-button.js';
import '../../public/assets/js/rich-text-link.js';
import '../../public/assets/js/news-form-builder.js';

const nfb = globalThis.ScoutMagicNewsFormBuilderInternals;
const { sanitizeHtml, isSafeUrlScheme, visibilityUiState } = nfb;

describe('news-form-builder.js: isSafeUrlScheme()', () => {
    it('allows a URL with no scheme at all', () => {
        ['/local/page', '#fragment', '?q=1', 'relative.html', ''].forEach((v) => {
            expect(isSafeUrlScheme(v)).toBe(true);
        });
    });

    it('allows every scheme on the allowlist', () => {
        expect(nfb.URL_SCHEME_ALLOWLIST).toEqual(['http', 'https', 'mailto', 'tel']);
        ['http://x.test', 'https://x.test', 'mailto:a@b.test', 'tel:+3212345'].forEach((v) => {
            expect(isSafeUrlScheme(v)).toBe(true);
        });
    });

    it('rejects javascript:', () => {
        expect(isSafeUrlScheme('javascript:alert(1)')).toBe(false);
    });

    it('rejects javascript: regardless of case', () => {
        ['JavaScript:alert(1)', 'JAVASCRIPT:alert(1)', 'jAvAsCrIpT:alert(1)'].forEach((v) => {
            expect(isSafeUrlScheme(v)).toBe(false);
        });
    });

    it('rejects javascript: with embedded tabs, newlines or carriage returns', () => {
        ['java\tscript:alert(1)', 'java\nscript:alert(1)', 'java\rscript:alert(1)',
         'jav\ta\nscri\rpt:alert(1)'].forEach((v) => {
            expect(isSafeUrlScheme(v)).toBe(false);
        });
    });

    it('rejects javascript: behind leading whitespace', () => {
        expect(isSafeUrlScheme('   javascript:alert(1)')).toBe(false);
        expect(isSafeUrlScheme('\n\t javascript:alert(1)')).toBe(false);
    });

    // The allowlist's whole point: a denylist would have to enumerate these.
    it('rejects every other scheme, not just the well-known dangerous ones', () => {
        ['data:text/html,<script>alert(1)</script>', 'vbscript:msgbox(1)',
         'file:///etc/passwd', 'blob:https://x.test/abc', 'ftp://x.test',
         'ws://x.test', 'about:blank', 'chrome://settings',
         'x-custom-scheme:whatever'].forEach((v) => {
            expect(isSafeUrlScheme(v)).toBe(false);
        });
    });

    it('coerces a non-string argument instead of throwing', () => {
        expect(() => isSafeUrlScheme(null)).not.toThrow();
        expect(() => isSafeUrlScheme(undefined)).not.toThrow();
        expect(() => isSafeUrlScheme(42)).not.toThrow();
    });
});

describe('news-form-builder.js: sanitizeHtml() — tags stripped with their content', () => {
    it('declares the expected strip list', () => {
        expect(nfb.HTML_SANITIZER_STRIP_WITH_CONTENT)
            .toEqual(['script', 'style', 'iframe', 'object', 'embed', 'form', 'textarea', 'select']);
    });

    it('removes a script element and its content entirely', () => {
        expect(sanitizeHtml('<script>alert(1)</script>')).toBe('');
        expect(sanitizeHtml('before<script>alert(1)</script>after')).toBe('beforeafter');
    });

    it('removes style, iframe, object, embed, form, textarea and select with content', () => {
        expect(sanitizeHtml('<style>body{display:none}</style>')).toBe('');
        expect(sanitizeHtml('<iframe src="https://evil.test"></iframe>')).toBe('');
        expect(sanitizeHtml('<object data="x.swf"></object>')).toBe('');
        expect(sanitizeHtml('<embed src="x.swf">')).toBe('');
        expect(sanitizeHtml('<textarea>hidden</textarea>')).toBe('');
        expect(sanitizeHtml('<select><option>a</option></select>')).toBe('');
    });

    it('removes a nested script inside otherwise allowed markup', () => {
        expect(sanitizeHtml('<p>keep<script>alert(1)</script></p>')).toBe('<p>keep</p>');
    });
});

describe('news-form-builder.js: sanitizeHtml() — non-allowlisted tags unwrapped', () => {
    it('declares the expected tag allowlist', () => {
        expect(Object.keys(nfb.HTML_SANITIZER_ALLOWED_TAGS).sort()).toEqual(
            ['a', 'b', 'blockquote', 'br', 'em', 'h2', 'h3', 'h4', 'i', 'img', 'li', 'ol', 'p', 'strong', 'u', 'ul'].sort());
    });

    it('drops a div but keeps its children', () => {
        expect(sanitizeHtml('<div><p>keep</p></div>')).toBe('<p>keep</p>');
    });

    it('drops a span but keeps its text', () => {
        expect(sanitizeHtml('<span>text</span>')).toBe('text');
    });

    it('recursively unwraps nested non-allowlisted tags', () => {
        expect(sanitizeHtml('<div><section><article><b>deep</b></article></section></div>'))
            .toBe('<b>deep</b>');
    });

    // The unwrap branch moves children before the node, then rewinds the walk
    // to the first moved child so the moved subtree is itself sanitized. That
    // pointer manipulation is easy to break in a refactor.
    it('still sanitizes content that was moved up by an unwrap', () => {
        expect(sanitizeHtml('<div><script>alert(1)</script></div>')).toBe('');
        expect(sanitizeHtml('<div><span onclick="alert(1)">x</span></div>')).toBe('x');
        expect(sanitizeHtml('<div><a href="javascript:alert(1)">x</a></div>')).toBe('<a>x</a>');
    });

    it('unwraps an empty non-allowlisted tag to nothing', () => {
        expect(sanitizeHtml('<div></div>')).toBe('');
    });

    it('preserves sibling order across an unwrap', () => {
        expect(sanitizeHtml('<b>1</b><div>2</div><i>3</i>')).toBe('<b>1</b>2<i>3</i>');
    });

    it('keeps every allowlisted tag as-is', () => {
        const html = '<h2>t</h2><h3>t</h3><h4>t</h4><p>t</p><strong>t</strong><em>t</em>'
            + '<u>t</u><b>t</b><i>t</i><ul><li>t</li></ul><ol><li>t</li></ol><blockquote>t</blockquote>';
        expect(sanitizeHtml(html)).toBe(html);
    });
});

describe('news-form-builder.js: sanitizeHtml() — attributes', () => {
    it('strips every on* event handler', () => {
        expect(sanitizeHtml('<p onclick="alert(1)">x</p>')).toBe('<p>x</p>');
        expect(sanitizeHtml('<p onmouseover="alert(1)" onfocus="alert(1)">x</p>')).toBe('<p>x</p>');
        expect(sanitizeHtml('<p ONCLICK="alert(1)">x</p>')).toBe('<p>x</p>');
    });

    // Mutation-checked: removing the `name.startsWith('on')` guard from
    // sanitizeHtmlAttributes() breaks NO black-box test, because no allowlist
    // currently contains an attribute starting with "on", so the per-tag
    // allowlist rejects every handler on its own. The guard is therefore
    // defence-in-depth against a future allowlist edit — and untestable
    // through sanitizeHtml() alone. This test drives sanitizeHtmlAttributes()
    // directly against a doctored allowlist so that layer is pinned on its
    // own merits and cannot be deleted as "redundant" without a failure.
    it('strips an on* handler even when an allowlist would admit it', () => {
        const allowed = nfb.HTML_SANITIZER_ALLOWED_TAGS;
        const original = allowed.p;
        allowed.p = ['onclick', 'title'];
        try {
            const el = document.createElement('p');
            el.setAttribute('onclick', 'alert(1)');
            el.setAttribute('title', 't');

            nfb.sanitizeHtmlAttributes(el, 'p');

            expect(el.hasAttribute('onclick')).toBe(false);
            expect(el.getAttribute('title')).toBe('t');
        } finally {
            allowed.p = original;
        }
    });

    it('strips attributes that are not allowlisted for that tag', () => {
        expect(sanitizeHtml('<p class="c" id="i" style="color:red">x</p>')).toBe('<p>x</p>');
        // href is allowed on <a>, never on <p>.
        expect(sanitizeHtml('<p href="https://x.test">x</p>')).toBe('<p>x</p>');
    });

    it('keeps the allowlisted attributes on <a>', () => {
        expect(sanitizeHtml('<a href="https://x.test" title="t">x</a>'))
            .toBe('<a href="https://x.test" title="t">x</a>');
    });

    it('drops an unsafe href but keeps the anchor and its text', () => {
        expect(sanitizeHtml('<a href="javascript:alert(1)">click</a>')).toBe('<a>click</a>');
        expect(sanitizeHtml('<a href="data:text/html,<script>alert(1)</script>">click</a>'))
            .toBe('<a>click</a>');
    });

    it('forces rel="noopener noreferrer" on target="_blank"', () => {
        const out = sanitizeHtml('<a href="https://x.test" target="_blank">x</a>');
        expect(out).toContain('rel="noopener noreferrer"');
        expect(out).toContain('target="_blank"');
    });

    it('overwrites an attacker-supplied rel on target="_blank"', () => {
        const out = sanitizeHtml('<a href="https://x.test" target="_blank" rel="opener">x</a>');
        expect(out).toContain('rel="noopener noreferrer"');
        expect(out).not.toContain('rel="opener"');
    });

    it('does not add rel when target is not _blank', () => {
        expect(sanitizeHtml('<a href="https://x.test">x</a>')).not.toContain('rel=');
    });
});

describe('news-form-builder.js: sanitizeHtml() — comments and edge inputs', () => {
    it('removes comment nodes', () => {
        expect(sanitizeHtml('<!-- secret -->text')).toBe('text');
        expect(sanitizeHtml('<p><!-- c -->x</p>')).toBe('<p>x</p>');
    });

    it('returns an empty string for empty, null and undefined input', () => {
        expect(sanitizeHtml('')).toBe('');
        expect(sanitizeHtml(null)).toBe('');
        expect(sanitizeHtml(undefined)).toBe('');
    });

    it('escapes bare text rather than dropping it', () => {
        expect(sanitizeHtml('plain text')).toBe('plain text');
        expect(sanitizeHtml('a &amp; b')).toBe('a &amp; b');
    });

    it('is idempotent — sanitizing its own output changes nothing', () => {
        const inputs = [
            '<p onclick="alert(1)">x</p>',
            '<div><a href="javascript:alert(1)" target="_blank">x</a></div>',
            '<span>a<script>b</script>c</span>',
            '<!-- c --><h2>t</h2>',
        ];
        inputs.forEach((html) => {
            const once = sanitizeHtml(html);
            expect(sanitizeHtml(once)).toBe(once);
        });
    });

    it('does not execute or load anything while sanitizing (DOMParser has no browsing context)', () => {
        // An <img onerror> would fire on a live element; a script would run.
        // Both must be inert here. <img> is now allowed (with a safe src), so
        // the image survives — but its onerror handler and the script must be
        // gone from the output.
        const out = sanitizeHtml('<img src="x" onerror="globalThis.__pwned = true"><script>globalThis.__pwned = true</script>');
        expect(globalThis.__pwned).toBeUndefined();
        expect(out).not.toContain('onerror');
        expect(out).not.toContain('script');
        expect(out).toContain('<img');
        expect(out).toContain('src="x"');
    });
});

describe('news-form-builder.js: visibility and AI-button predicates', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('treats a missing visibility control as public', () => {
        expect(nfb.isPublicAccess()).toBe(true);
    });

    it('treats public and direct_link as public access, everything else as not', () => {
        const cases = { public: true, direct_link: true, identified: false, members: false };
        Object.entries(cases).forEach(([value, expected]) => {
            document.body.innerHTML = `<input type="radio" name="visibility" value="${value}" checked>`;
            expect(nfb.isPublicAccess()).toBe(expected);
        });
    });

    it('reports no title or content on an empty form', () => {
        expect(nfb.hasTitleOrContent()).toBe(false);
    });

    it('reports content once the title has a non-whitespace value', () => {
        document.body.innerHTML = '<input name="title" value="   ">';
        expect(nfb.hasTitleOrContent()).toBe(false);

        document.querySelector('input[name="title"]').value = 'A title';
        expect(nfb.hasTitleOrContent()).toBe(true);
    });
});

describe('news-form-builder.js: setAiButtonBusy() — the icon-only AI buttons', () => {
    beforeEach(() => {
        document.body.innerHTML = '<button id="ai" title="Générer avec l\'IA"><i class="bi bi-magic"></i></button>';
    });

    function btn() { return document.getElementById('ai'); }

    it('swaps the wand for a spinner and disables the button while generating', () => {
        nfb.setAiButtonBusy(btn(), true);

        expect(btn().disabled).toBe(true);
        expect(btn().dataset.busy).toBe('1');
        expect(btn().querySelector('i').className).toBe('spinner-border spinner-border-sm');
    });

    it('puts the wand back and re-enables the button when generation ends', () => {
        nfb.setAiButtonBusy(btn(), true);
        nfb.setAiButtonBusy(btn(), false);

        expect(btn().disabled).toBe(false);
        expect(btn().dataset.busy).toBe('');
        expect(btn().querySelector('i').className).toBe('bi bi-magic');
    });

    // The button carries no text at all now, so the old busy marker
    // (textContent = 'Génération…') would have deleted the icon element
    // itself and left an empty square that never came back.
    it('never touches the button label, which is the icon', () => {
        nfb.setAiButtonBusy(btn(), true);

        expect(btn().querySelector('i')).not.toBeNull();
        expect(btn().getAttribute('title')).toBe("Générer avec l'IA");
    });

    it('does nothing when the button is absent from the page', () => {
        expect(() => nfb.setAiButtonBusy(null, true)).not.toThrow();
    });
});

// A source-level lock rather than a behavioural one: `addFieldEditRow()`
// writes its argument straight into `innerHTML`, and the editor's data now
// reaches this file as parsed JSON from a `<script type="application/json">`
// island — DOM text, the source CodeQL follows into exactly that sink. The
// two call sites that used to build their markup by concatenating a field's
// id go through `addFieldCaptionRow()` instead, which builds the node and
// sets `textContent`. This test keeps it that way: a caller that starts
// concatenating again would reintroduce the alert, and no behavioural test
// would notice as long as the id stayed an integer.
describe('news-form-builder.js: addFieldEditRow() is only ever handed a literal', () => {
    it('no call site concatenates a value into the markup it writes', async () => {
        const { readFileSync } = await import('node:fs');
        const { fileURLToPath } = await import('node:url');
        const { dirname, resolve } = await import('node:path');
        const here = dirname(fileURLToPath(import.meta.url));
        const source = readFileSync(
            resolve(here, '../../public/assets/js/news-form-builder.js'),
            'utf8',
        );

        // Every call, its argument list flattened onto one line. The
        // definition itself (`function addFieldEditRow(`) is excluded.
        const calls = [...source.matchAll(/(?<!function\s)addFieldEditRow\(([\s\S]*?)\);/g)]
            .map((m) => m[1].replace(/\s+/g, ' ').trim());

        expect(calls.length).toBeGreaterThan(0);
        calls.forEach((args) => {
            // `panel, ''` or `panel, '<span …>text</span>'` — a single
            // quoted literal after the panel, and no ` + ` splicing.
            expect(args, `addFieldEditRow(${args})`).not.toMatch(/\s\+\s/);
        });
    });
});

// The editor's Visibilité control decides four things at once, and three
// of them are only ever a courtesy: the server refuses indexing for
// `direct_link` and `identified` on its own (Service\ArticleService::
// enforceSeoRules), and derives the form's access from the same value.
// Disabling the SEO controls spares the author a choice that would be
// discarded; it is never the protection. These cases pin the rules as a
// table so a fifth visibility cannot be added without deciding them.
describe('news-form-builder.js: visibilityUiState()', () => {
    it('lets Public and Lien direct answer a form without signing in', () => {
        expect(visibilityUiState('public').formAccessIsPublic).toBe(true);
        expect(visibilityUiState('direct_link').formAccessIsPublic).toBe(true);
    });

    it('requires a session to answer the form of every restricted article', () => {
        ['identified', 'chief', 'admin'].forEach((v) => {
            expect(visibilityUiState(v).formAccessIsPublic, v).toBe(false);
        });
    });

    it('enables indexing for a Public article only', () => {
        // Issue #845: every other visibility is refused by the server —
        // direct_link is in no list, and identified, chief and admin pages
        // would send a search engine's visitors to a refusal.
        expect(visibilityUiState('public').seoEnabled).toBe(true);
        ['identified', 'chief', 'admin', 'direct_link'].forEach((v) => {
            expect(visibilityUiState(v).seoEnabled, v).toBe(false);
        });
    });

    it('shows each explanatory note only under its own visibility', () => {
        expect(visibilityUiState('direct_link').showDirectLinkHelp).toBe(true);
        expect(visibilityUiState('direct_link').showIdentifiedHelp).toBe(false);
        expect(visibilityUiState('identified').showIdentifiedHelp).toBe(true);
        expect(visibilityUiState('identified').showDirectLinkHelp).toBe(false);
        ['public', 'chief', 'admin'].forEach((v) => {
            expect(visibilityUiState(v).showDirectLinkHelp, v).toBe(false);
            expect(visibilityUiState(v).showIdentifiedHelp, v).toBe(false);
        });
    });

    it('treats an unknown value as an ordinary restricted one rather than throwing', () => {
        const state = visibilityUiState('something-else');

        expect(state.formAccessIsPublic).toBe(false);
        expect(state.seoEnabled).toBe(false);
        expect(state.showDirectLinkHelp).toBe(false);
        expect(state.showIdentifiedHelp).toBe(false);
    });
});

// The editor's own rendering, which the sanitizer cases above never touch.
//
// design.md §7.12 bounds every image inside a `.rich-text` container, and
// every DISPLAY container carried the class while neither EDITOR did. The
// article a reader saw was correct; the box its author typed into let a
// 4000px photo run off a phone screen — same HTML, same page, two answers
// (#181).
//
// Asserted on the element this factory actually builds rather than on the
// line that builds it: a refactor to classList.add() changes nothing a
// reader would notice, and a test that went red on it would be measuring
// the source instead of the behaviour.
describe('news-form-builder.js: createRichTextEditor()', () => {
    it('bounds an image in the box being typed into, as on the published page', () => {
        const { editable } = nfb.createRichTextEditor('<p>Bonjour</p>', null, null);

        expect(editable.classList.contains('rich-text')).toBe(true);
        // Still a form control: the class is added to what was there, and
        // dropping `form-control` would restyle every editor on the site.
        expect(editable.classList.contains('form-control')).toBe(true);
    });

    it('is the contenteditable the author writes in, not a preview', () => {
        const { editable } = nfb.createRichTextEditor('', null, null);

        // The property, not the attribute: jsdom does not reflect
        // contentEditable to an attribute, so getAttribute() answers null
        // on an element a browser would happily let you type into.
        expect(editable.contentEditable).toBe('true');
        expect(editable.getAttribute('role')).toBe('textbox');
    });

    // #885: the article body had its own toolbar, which sent formatBlock a
    // bare `h2` — not a form every engine accepts — and, like the shared
    // one, let the engine wrap a whole list in a heading. Its standard
    // buttons are now the shared toolbar's.
    it('takes a list item out of its list when made a heading, and reports the change', () => {
        const execCommand = vi.fn(() => true);
        document.execCommand = execCommand;
        const onChange = vi.fn();
        const { wrapper, editable } = nfb.createRichTextEditor('<ul><li>un</li><li>deux</li></ul>', onChange, null);
        document.body.replaceChildren(wrapper);

        const range = document.createRange();
        range.setStart(editable.querySelector('li').firstChild, 1);
        range.collapse(true);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        wrapper.querySelector('button[title="Titre 2"]').dispatchEvent(new Event('click'));

        expect(editable.innerHTML).toBe('<h2>un</h2><ul><li>deux</li></ul>');
        expect(execCommand).not.toHaveBeenCalled();
        expect(onChange).toHaveBeenLastCalledWith('<h2>un</h2><ul><li>deux</li></ul>');
    });

    it('asks the engine for a heading in the angle brackets it accepts', () => {
        const execCommand = vi.fn(() => true);
        document.execCommand = execCommand;
        const { wrapper, editable } = nfb.createRichTextEditor('<p>Bonjour</p>', null, null);
        document.body.replaceChildren(wrapper);

        const range = document.createRange();
        range.selectNodeContents(editable.querySelector('p'));
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        wrapper.querySelector('button[title="Titre 3"]').dispatchEvent(new Event('click'));

        expect(execCommand).toHaveBeenCalledWith('formatBlock', false, '<h3>');
    });

    it('says so in an error toast when the image upload never reaches the server', async () => {
        const originalFetch = global.fetch;
        global.fetch = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));
        try {
            document.body.replaceChildren();
            const { wrapper } = nfb.createRichTextEditor('', null, null);
            document.body.appendChild(wrapper);
            const imageInput = wrapper.querySelector('input[type="file"]');
            Object.defineProperty(imageInput, 'files', {
                value: [new File(['x'], 'photo.png', { type: 'image/png' })],
                configurable: true,
            });

            imageInput.dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
            expect(document.querySelector('.toast-body').textContent).toBe("Erreur lors de l'envoi de l'image.");
        } finally {
            global.fetch = originalFetch;
        }
    });

    it('keeps its own image button out of the shared toolbar', () => {
        const { wrapper } = nfb.createRichTextEditor('', null, null);

        const image = wrapper.querySelector('button[title="Insérer une image"]');
        expect(image.dataset.command).toBeUndefined();
        expect(wrapper.querySelectorAll('[data-command]')).toHaveLength(10);
    });
});

// The Référencement card is disabled outside « Public » (issue #845), and
// coming back to « Public » re-enables it — but never the AI keywords
// button on its own: that one also needs a title or some content, and
// stays disabled while its request runs.
describe('news-form-builder.js: the Référencement card follows the visibility', () => {
    async function loadEditor(title) {
        document.body.innerHTML = `
            <input name="title" value="${title}">
            <div id="news-visibility-group">
                <input type="radio" name="visibility" value="public" checked>
                <input type="radio" name="visibility" value="identified">
            </div>
            <div id="news-seo-section">
                <input type="checkbox" id="is_indexed">
                <button type="button" id="news-ai-keywords-btn"><i></i></button>
            </div>`;
        vi.resetModules();
        await import('../../public/assets/js/news-form-builder.js?editor=' + Math.random());
        return {
            indexed: document.getElementById('is_indexed'),
            keywords: document.getElementById('news-ai-keywords-btn'),
        };
    }

    function choose(value) {
        const radio = document.querySelector(`input[name="visibility"][value="${value}"]`);
        radio.checked = true;
        radio.dispatchEvent(new window.Event('change'));
    }

    it('back to Public, re-enables the card but not the AI keywords without a title', async () => {
        const { indexed, keywords } = await loadEditor('');
        choose('identified');
        expect(indexed.disabled).toBe(true);
        expect(keywords.disabled).toBe(true);

        choose('public');

        expect(indexed.disabled).toBe(false);
        expect(keywords.disabled).toBe(true);
    });

    it('back to Public with a title, re-enables the AI keywords too', async () => {
        const { keywords } = await loadEditor('Souper');
        choose('identified');
        expect(keywords.disabled).toBe(true);

        choose('public');

        expect(keywords.disabled).toBe(false);
    });

    it('leaves a keywords request in flight disabled', async () => {
        const { keywords } = await loadEditor('Souper');
        keywords.disabled = true;
        keywords.dataset.busy = '1';

        choose('identified');
        choose('public');

        expect(keywords.disabled).toBe(true);
    });
});

// Reordering the form's fields (issue #961). The new order shows at once;
// the server is told afterwards, and a refusal used to pass unnoticed: the
// screen kept an order the server had not kept, and the next reload
// reversed it without a word. The request was also sent as POST to a route
// registered for PATCH, which the router never matches — so every reorder
// failed, and the missing check is what hid it.
describe('news-form-builder.js: reordering the form fields', () => {
    const FIELDS = [
        { id: 10, field_type: 'text', label: 'Bloc de texte', is_required: true, confirmation_text: '<p>x</p>' },
        { id: 11, field_type: 'short_text', label: 'Alpha', is_required: true },
        { id: 12, field_type: 'short_text', label: 'Bravo', is_required: true },
        { id: 13, field_type: 'short_text', label: 'Charlie', is_required: true },
    ];

    async function loadEditor(fields = FIELDS) {
        document.body.innerHTML = `
            <script type="application/json" id="news-editor-data">${JSON.stringify({ articleId: 7, fields })}</script>
            <div id="news-fields-list"></div>
            <button type="button" id="news-add-field-btn"></button>
            <div id="news-field-type-picker" class="d-none">
                <div id="news-field-type-grid"></div>
                <button type="button" id="news-field-picker-close"></button>
            </div>`;
        vi.resetModules();
        await import('../../public/assets/js/news-form-builder.js?reorder=' + Math.random());
    }

    function labels() {
        return [...document.querySelectorAll('#news-fields-list .flex-grow-1')]
            .map((el) => el.textContent.replace(/\s*\*$/, '').trim());
    }

    function rowOf(label) {
        return [...document.querySelectorAll('#news-fields-list > div')]
            .find((row) => row.textContent.includes(label));
    }

    function click(label, button) {
        rowOf(label).querySelector(button).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    }

    function stubApi(...responses) {
        const postJson = vi.fn();
        responses.forEach((response) => postJson.mockImplementationOnce(() => response));
        postJson.mockImplementation(() => Promise.resolve({ ok: true, status: 200, data: { success: true } }));
        window.ScoutMagicApi.postJson = postJson;
        const toast = vi.fn();
        window.ScoutMagicToast = { show: toast };

        return { postJson, toast };
    }

    const refused = (data = {}) => Promise.resolve({ ok: false, status: 403, data });

    beforeEach(() => {
        vi.restoreAllMocks();
    });

    it('sends the new order as PATCH, the method the route is registered for', async () => {
        await loadEditor();
        const { postJson } = stubApi();

        click('Bravo', '.news-move-up');

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson).toHaveBeenCalledWith(
            '/news/7/form/fields/reorder',
            { ids: [10, 12, 11, 13] },
            { method: 'PATCH' },
        );
    });

    it('keeps the new order and says nothing when the server accepts it', async () => {
        await loadEditor();
        const { toast } = stubApi();

        click('Bravo', '.news-move-up');
        await Promise.resolve();
        await Promise.resolve();

        expect(toast).not.toHaveBeenCalled();
        expect(labels()).toEqual(['Bloc de texte', 'Bravo', 'Alpha', 'Charlie']);
    });

    it('announces a refusal with the server message and puts the order back', async () => {
        await loadEditor();
        const { toast } = stubApi(refused({ error: 'Accès refusé.' }));

        click('Bravo', '.news-move-up');
        expect(labels()).toEqual(['Bloc de texte', 'Bravo', 'Alpha', 'Charlie']);
        await Promise.resolve();
        await Promise.resolve();

        expect(toast).toHaveBeenCalledWith('Accès refusé.', { variant: 'error' });
        expect(labels()).toEqual(['Bloc de texte', 'Alpha', 'Bravo', 'Charlie']);
    });

    it('says it in French when the failure carries no message (network down)', async () => {
        await loadEditor();
        const { toast } = stubApi(Promise.resolve({ ok: false, status: 0, data: null }));

        click('Charlie', '.news-move-up');
        await Promise.resolve();
        await Promise.resolve();

        expect(toast).toHaveBeenCalledWith(
            "Le nouvel ordre n'a pas pu être enregistré. L'ordre précédent a été rétabli.",
            { variant: 'error' },
        );
        expect(labels()).toEqual(['Bloc de texte', 'Alpha', 'Bravo', 'Charlie']);
    });

    it('goes back to the last order the server kept, not to the one just before', async () => {
        await loadEditor();
        // First move accepted, the two next ones refused.
        const { toast } = stubApi(
            Promise.resolve({ ok: true, status: 200, data: { success: true } }),
            refused(),
            refused(),
        );

        click('Bravo', '.news-move-up');
        await Promise.resolve();
        await Promise.resolve();
        expect(labels()).toEqual(['Bloc de texte', 'Bravo', 'Alpha', 'Charlie']);

        click('Charlie', '.news-move-up');
        click('Charlie', '.news-move-up');
        await Promise.resolve();
        await Promise.resolve();
        await Promise.resolve();

        expect(toast).toHaveBeenCalled();
        expect(labels()).toEqual(['Bloc de texte', 'Bravo', 'Alpha', 'Charlie']);
    });

    it('sends one request at a time, the next one only once the first is answered', async () => {
        await loadEditor();
        let answerFirst;
        const first = new Promise((resolve) => { answerFirst = resolve; });
        const { postJson, toast } = stubApi(first, refused());

        click('Bravo', '.news-move-up');
        click('Charlie', '.news-move-up');
        expect(postJson).toHaveBeenCalledTimes(1);

        answerFirst({ ok: true, status: 200, data: { success: true } });
        await Promise.resolve();
        await Promise.resolve();
        await Promise.resolve();

        // The second goes out with the order as it is by then...
        expect(postJson).toHaveBeenCalledTimes(2);
        expect(postJson.mock.calls[1][1]).toEqual({ ids: [10, 12, 13, 11] });
        await Promise.resolve();
        await Promise.resolve();

        // ...and when it is refused, the screen goes back to what the FIRST
        // one left on the server, which it had accepted.
        expect(toast).toHaveBeenCalledTimes(1);
        expect(labels()).toEqual(['Bloc de texte', 'Bravo', 'Alpha', 'Charlie']);
    });

    it('does not send an order that leaves out a field the author just deleted', async () => {
        await loadEditor();
        const { postJson, toast } = stubApi();

        // Deleting is local until the form is saved; the server still holds
        // all four fields and refuses a list that omits one.
        rowOf('Alpha').querySelector('.btn-outline-danger').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
        click('Charlie', '.news-move-up');

        expect(postJson).not.toHaveBeenCalled();
        expect(toast).not.toHaveBeenCalled();
        // The order shown is the one the form save will send.
        expect(labels()).toEqual(['Bloc de texte', 'Charlie', 'Bravo']);
    });
});

// Issue #1120 (audit SEC-025): the payment summary used to concatenate a
// field's `dataset.label` into an innerHTML string. Every innerHTML left in
// this file must be fed by literals — never a dataset value, an input's
// value, a field label or a joined list of built lines. Each assignment is
// read as a whole statement, up to its `;`, so a value built on the lines
// after `x.innerHTML =` is read too, and `+=` counts as an assignment. The
// one indirection, `addFieldEditRow(panel, html)` → `div.innerHTML = html`,
// is pinned by the test above: every caller hands it a literal.
describe('news-form-builder.js: no form data reaches innerHTML', () => {
    it('no innerHTML assignment reads a dataset, a value, a label or a joined list', async () => {
        const { readFileSync } = await import('node:fs');
        const { fileURLToPath } = await import('node:url');
        const { dirname, resolve } = await import('node:path');
        const here = dirname(fileURLToPath(import.meta.url));
        const source = readFileSync(
            resolve(here, '../../public/assets/js/news-form-builder.js'),
            'utf8',
        );
        const statements = [...source.matchAll(/\.innerHTML\s*\+?=([\s\S]*?);/g)].map((m) => m[1]);

        expect(statements.length).toBeGreaterThan(0);
        // The multi-line one exists, so the whole-statement read is exercised.
        expect(statements.some((value) => value.includes('\n'))).toBe(true);
        for (const value of statements) {
            // `cmd.label` and `t.label` are the toolbar and field-type
            // constants defined in this file, not anything a person typed;
            // `html` is addFieldEditRow's parameter, covered above.
            const rest = value.replace(/\b(cmd|t)\.label\b/g, '');
            expect(rest).not.toMatch(/dataset|\.join\(|\.value\b|\.label\b/);
        }
    });
});
