// Isolated JavaScript unit test — jsdom DOM only. No PHP server, no MySQL,
// no network: fetch is mocked and the site-wide dialog
// (window.ScoutMagicConfirm, loaded by base.html.twig in production) is
// stubbed, so the answer to the start-sending confirmation is something
// the test chooses rather than something a real modal has to be clicked
// for.
//
// Exercises the REAL public/assets/js/mass-mail-compose.js (imported
// below, never reimplemented) on top of the real api.js envelope, with
// the page's payload handed over in the JSON island exactly as
// modules/mass_mail/views/compose.html.twig writes it.
//
// SCOPE. The composition page is mostly ordinary forms — saving, adding an
// attachment, changing status and sending a test are POSTs that redirect,
// and they work with this script absent. What is covered here is what the
// script alone decides, and what a wrong answer makes expensive:
//   - the start-sending confirmation, whose whole point is that a refusal
//     reaches no endpoint (an email cannot be un-sent);
//   - the merge preview's offset, which is what row the test send carries:
//     showing row 2 and sending row 1 would be a wrong personalisation
//     nobody notices until it is in a mailbox;
//   - variable insertion, which exists so a column name is never mistyped;
//   - the list type reshaping the form, since the scout-year block and the
//     mail-merge zone are mutually exclusive by rule, not by luck.
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Installs the page's server data the way the template does — a
 * `<script type="application/json">` island. ScoutMagicApi.pageData()
 * reads it.
 */
function installIsland(id, data) {
    document.getElementById(id)?.remove();
    const el = document.createElement('script');
    el.type = 'application/json';
    el.id = id;
    el.textContent = JSON.stringify(data);
    document.body.appendChild(el);
}

function jsonResponse(data) {
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(data) });
}

async function settle() {
    await new Promise((resolve) => setTimeout(resolve, 0));
}

const START_SENDING_MESSAGE =
    'Lancer l\'envoi ? La liste des destinataires sera figée et l\'envoi ne pourra plus être annulé.';

/** The composition page's markup, trimmed to what the script reaches for. */
function buildDom({ status = 'draft', listType = 'default_section', merge = false, composition = true } = {}) {
    document.head.innerHTML = '<meta name="csrf-token" content="tok">';
    // `composition: false` is the test-mode publipostage screen, which
    // renders no #mm-compose-form at all — the composition would be the
    // same email a second time. The script has to keep working there.
    const compositionMarkup = `
        <form id="mm-compose-form">
            <select id="mm-list">
                <option value="default_section:2" data-list-type="default_section"${listType === 'default_section' ? ' selected' : ''}>Section</option>
                <option value="external:" data-list-type="external"${listType === 'external' ? ' selected' : ''}>Inscriptions</option>
                <option value="mail_merge:" data-list-type="mail_merge"${listType === 'mail_merge' ? ' selected' : ''}>Publipostage</option>
                <option value="default_former_members:" data-list-type="default_former_members"${listType === 'default_former_members' ? ' selected' : ''}>Anciens</option>
                <option value="custom:11" data-list-type="custom" data-member-groups="1" data-contact-groups="1">Staff élargi</option>
                <option value="custom:12" data-list-type="custom" data-member-groups="0" data-contact-groups="1">Partenaires locaux</option>
                <option value="custom:13" data-list-type="custom" data-member-groups="1" data-contact-groups="0">Animateurs et trésorier</option>
                <option value="custom:14" data-list-type="custom" data-member-groups="0" data-contact-groups="0">Liste vide</option>
            </select>
            <p id="mm-merge-list-note" class="d-none"></p>
            <p id="mm-external-list-note" class="d-none"></p>
            <p id="mm-former-list-note" class="d-none"></p>

            <div id="mm-merge-zone" class="d-none">
                <input type="hidden" id="mm-audience-id" name="audience_id" value="">
                <div id="mm-merge-upload-state">
                    <div id="mm-merge-drop-zone">
                        <input type="file" id="mm-merge-file">
                        <p id="mm-merge-chosen"></p>
                    </div>
                </div>
                <div id="mm-merge-info-state" class="d-none">
                    <div id="mm-merge-filename"></div>
                    <div id="mm-merge-meta"></div>
                    <button type="button" id="mm-merge-replace-btn">Remplacer</button>
                    <div id="mm-merge-columns"></div>
                </div>
                <div id="mm-merge-warnings" class="d-none"></div>
                <div id="mm-merge-error" class="d-none"></div>
            </div>

            <div id="mm-scout-year-zone">
                <div id="mm-scout-year-group">
                    <input type="checkbox" class="mm-year-checkbox" id="mm-year-current" value="2" data-warning="" checked>
                    <input type="checkbox" class="mm-year-checkbox" id="mm-year-next" value="3" data-warning="Année à venir : la liste s'appuie sur Desk.">
                </div>
                <p id="mm-custom-list-mixed-note" class="d-none"></p>
                <p id="mm-custom-list-contacts-note" class="d-none"></p>
                <div id="mm-future-year-warning" class="d-none"></div>
            </div>

            <input type="text" id="mm-subject" name="subject" value="">
            <div class="rich-text-form-field">
                <div id="mm-variable-dropdown" class="dropdown">
                    <ul id="mm-variable-menu">
                        <li><button type="button" class="mm-variable-item" data-column="Prénom">Prénom</button></li>
                    </ul>
                </div>
                <div id="mm-body-content" contenteditable="true"></div>
            </div>
        </form>`;

    document.body.innerHTML = `
        ${composition ? compositionMarkup : ''}

        ${merge ? `
        <div id="mm-merge-preview-zone">
            <button type="button" id="mm-merge-prev-btn"></button>
            <span id="mm-merge-preview-position"></span>
            <button type="button" id="mm-merge-next-btn"></button>
            <p id="mm-merge-preview-recipient"></p>
            <span id="mm-merge-preview-recipient-note"></span>
            <div id="mm-merge-preview-warnings" class="d-none"></div>
            <strong id="mm-merge-preview-subject"></strong>
            <div id="mm-merge-preview-body"></div>
        </div>` : ''}

        <form id="mm-test-send-form">
            <input type="hidden" id="mm-merge-offset" name="merge_offset" value="0">
            <input type="email" id="mm-test-send-email" name="to" value="">
            <button type="submit" id="mm-test-send-btn">Envoyer le test</button>
        </form>

        <form id="mm-start-sending-form">
            <input type="hidden" name="action" value="start_sending">
            <button type="submit">Lancer l'envoi</button>
        </form>
    `;
    installIsland('mass-mail-compose-data', { emailId: 7, status });
}

/**
 * @param {{status?: string, listType?: string, merge?: boolean, composition?: boolean, fetch?: Function}} [options]
 */
async function boot(options = {}) {
    buildDom(options);
    global.fetch = vi.fn(options.fetch || (() => jsonResponse({ success: true })));
    vi.resetModules();
    await import('../../public/assets/js/api.js');
    // The shared drop behaviour the audience zone binds to, loaded exactly
    // as compose.html.twig loads it — the import path is only reachable
    // through it.
    await import('../../public/assets/js/drop-zone.js');
    await import('../../public/assets/js/mass-mail-compose.js');
    await settle();
}

/**
 * Hands the drop zone a file the way a chief does — the picker's own
 * `change`, which is what ScoutMagicDropZone listens to.
 *
 * @param {string} name
 */
function chooseFile(name) {
    const input = /** @type {HTMLInputElement} */ (document.getElementById('mm-merge-file'));
    Object.defineProperty(input, 'files', { configurable: true, value: [new File(['x'], name)] });
    input.dispatchEvent(new Event('change'));
}

/** One merge-preview payload as the server returns it. */
function preview(overrides = {}) {
    return {
        success: true,
        preview: Object.assign({
            offset: 0,
            total: 2,
            row_index: 2,
            recipient_label: 'kaa@example.test',
            subject: 'Camp Kaa',
            body_html: '<p>Cher Kaa</p>',
            unknown_tokens: [],
            missing_values: [],
        }, overrides),
    };
}

beforeEach(() => {
    vi.resetModules();
    vi.restoreAllMocks();
    global.fetch = vi.fn(() => jsonResponse({ success: true }));
    window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
    window.ScoutMagicToast = { show: vi.fn() };
    // jsdom does not implement form submission; the script calls it
    // directly once the confirmation is answered.
    HTMLFormElement.prototype.submit = vi.fn();
    document.execCommand = vi.fn(() => true);
});

describe('mass-mail-compose.js: starting the send', () => {
    it('asks the shared confirmation with the live count, never the native box', async () => {
        const nativeConfirm = vi.fn(() => true);
        window.confirm = nativeConfirm;
        await boot({ status: 'test' });
        global.fetch = vi.fn(() => jsonResponse({ success: true, count: 42, kind: 'messages', members: 40, rows: null }));

        document.getElementById('mm-start-sending-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(fetch.mock.calls[0][0]).toBe('/mass-mail/7/recipient-count');
        // Messages, one per address, and the members apart (issue #999).
        expect(window.ScoutMagicConfirm.ask).toHaveBeenCalledWith({
            message: 'Cet email partira en 42 messages · 40 animés ciblés. ' + START_SENDING_MESSAGE,
            confirmLabel: 'Envoyer',
            variant: 'primary',
        });
        expect(nativeConfirm).not.toHaveBeenCalled();
    });

    it('counts a mail merge in messages, for the lines of the file', async () => {
        await boot({ status: 'test', listType: 'mail_merge' });
        global.fetch = vi.fn(() => jsonResponse({ success: true, count: 2, kind: 'messages', members: 0, rows: 1 }));

        document.getElementById('mm-start-sending-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(window.ScoutMagicConfirm.ask.mock.calls[0][0].message)
            .toBe('Cet email partira en 2 messages pour 1 ligne du fichier. ' + START_SENDING_MESSAGE);
    });

    it('says a list of members without any address still designates somebody', async () => {
        await boot({ status: 'test' });
        global.fetch = vi.fn(() => jsonResponse({ success: true, count: 0, kind: 'messages', members: 1, rows: null }));

        document.getElementById('mm-start-sending-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(window.ScoutMagicConfirm.ask.mock.calls[0][0].message)
            .toBe('Cet email partira en 0 message · 1 animé ciblé. ' + START_SENDING_MESSAGE);
    });

    /**
     * Still asks — a list that cannot be counted can still be sent — but
     * with the server's reason in the question, not a silent dialog that
     * reads like the ordinary one (issue #579).
     */
    it('still asks when the count cannot be had, and says why', async () => {
        await boot({ status: 'test' });
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Liste externe indisponible.' }));

        document.getElementById('mm-start-sending-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(window.ScoutMagicConfirm.ask.mock.calls[0][0].message).toBe(
            "Le nombre de destinataires n'a pas pu être calculé : Liste externe indisponible. "
            + START_SENDING_MESSAGE
        );
    });

    it('ends a reason the server gave without a full stop with one', async () => {
        await boot({ status: 'test' });
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: '  Audience purgée ' }));

        document.getElementById('mm-start-sending-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(window.ScoutMagicConfirm.ask.mock.calls[0][0].message).toBe(
            "Le nombre de destinataires n'a pas pu être calculé : Audience purgée. " + START_SENDING_MESSAGE
        );
    });

    it('still says the count failed when there is no reason to give', async () => {
        await boot({ status: 'test' });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        document.getElementById('mm-start-sending-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(window.ScoutMagicConfirm.ask.mock.calls[0][0].message).toBe(
            "Le nombre de destinataires n'a pas pu être calculé. " + START_SENDING_MESSAGE
        );
    });

    it('submits nothing when the manager says no', async () => {
        window.ScoutMagicConfirm.ask = vi.fn(() => Promise.resolve(false));
        await boot({ status: 'test' });
        const form = document.getElementById('mm-start-sending-form');

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(form.submit).not.toHaveBeenCalled();
        expect(form.dataset.confirmed).toBeUndefined();
    });

    it('submits the form once the manager agrees', async () => {
        await boot({ status: 'test' });
        const form = document.getElementById('mm-start-sending-form');

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(form.dataset.confirmed).toBe('1');
        expect(form.submit).toHaveBeenCalled();
    });
});

describe('mass-mail-compose.js: the list type reshapes the form', () => {
    it('swaps the scout-year block for the mail-merge zone', async () => {
        await boot();
        const select = document.getElementById('mm-list');
        expect(document.getElementById('mm-scout-year-zone').classList.contains('d-none')).toBe(false);
        expect(document.getElementById('mm-merge-zone').classList.contains('d-none')).toBe(true);

        select.value = 'mail_merge:';
        select.dispatchEvent(new Event('change'));

        expect(document.getElementById('mm-scout-year-zone').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('mm-merge-zone').classList.contains('d-none')).toBe(false);
        expect(document.getElementById('mm-merge-list-note').classList.contains('d-none')).toBe(false);
    });

    it('hides the scout years for a list whose year is fixed by its own module, and says why', async () => {
        await boot();
        const select = document.getElementById('mm-list');

        select.value = 'external:';
        select.dispatchEvent(new Event('change'));

        expect(document.getElementById('mm-scout-year-zone').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('mm-external-list-note').classList.contains('d-none')).toBe(false);
    });

    it('hides the scout years for the former members, whose year is their own last active one', async () => {
        await boot();
        const select = document.getElementById('mm-list');

        select.value = 'default_former_members:';
        select.dispatchEvent(new Event('change'));

        expect(document.getElementById('mm-scout-year-zone').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('mm-former-list-note').classList.contains('d-none')).toBe(false);
        expect(document.getElementById('mm-external-list-note').classList.contains('d-none')).toBe(true);

        // And it comes back for a list that IS scoped by a scout year.
        select.value = 'default_section:2';
        select.dispatchEvent(new Event('change'));

        expect(document.getElementById('mm-scout-year-zone').classList.contains('d-none')).toBe(false);
        expect(document.getElementById('mm-former-list-note').classList.contains('d-none')).toBe(true);
    });

    describe('the sentence on what the years change for a custom list', () => {
        function choose(value) {
            const select = document.getElementById('mm-list');
            select.value = value;
            select.dispatchEvent(new Event('change'));
        }
        const mixed = () => !document.getElementById('mm-custom-list-mixed-note').classList.contains('d-none');
        const contactsOnly = () => !document.getElementById('mm-custom-list-contacts-note').classList.contains('d-none');

        it('says the years apply to the member groups when the list holds both kinds', async () => {
            await boot();
            choose('custom:11');

            expect(mixed()).toBe(true);
            expect(contactsOnly()).toBe(false);
            // The years still matter for its member groups.
            expect(document.getElementById('mm-scout-year-zone').classList.contains('d-none')).toBe(false);
        });

        it('says the year changes nothing for a list of contact groups only', async () => {
            await boot();
            choose('custom:12');

            expect(mixed()).toBe(false);
            expect(contactsOnly()).toBe(true);
        });

        it('says nothing for a list of member groups only, nor for a list without any group', async () => {
            await boot();
            choose('custom:13');
            expect(mixed()).toBe(false);
            expect(contactsOnly()).toBe(false);

            choose('custom:14');
            expect(mixed()).toBe(false);
            expect(contactsOnly()).toBe(false);
        });

        it('says nothing again once a default list is chosen', async () => {
            await boot();
            choose('custom:11');
            expect(mixed()).toBe(true);

            choose('default_section:2');
            expect(mixed()).toBe(false);
            expect(contactsOnly()).toBe(false);

            choose('custom:12');
            expect(contactsOnly()).toBe(true);

            choose('external:');
            expect(mixed()).toBe(false);
            expect(contactsOnly()).toBe(false);
        });
    });

    it('shows the server-written future-year warning only while such a year is ticked', async () => {
        await boot();
        const box = document.getElementById('mm-future-year-warning');
        expect(box.classList.contains('d-none')).toBe(true);

        const next = document.getElementById('mm-year-next');
        next.checked = true;
        next.dispatchEvent(new Event('change', { bubbles: true }));

        expect(box.classList.contains('d-none')).toBe(false);
        expect(box.textContent).toBe("Année à venir : la liste s'appuie sur Desk.");

        next.checked = false;
        next.dispatchEvent(new Event('change', { bubbles: true }));
        expect(box.classList.contains('d-none')).toBe(true);
    });
});

describe('mass-mail-compose.js: the per-recipient preview', () => {
    /**
     * NO offset on the opening call, and that is the whole point rather
     * than a shortened URL: an omitted offset is what asks the server for
     * a row at random. Row 1 is the line whose values the author already
     * had in front of them while writing, so it is the one line that
     * proves nothing about the merge.
     */
    it('asks for somebody at random as soon as a mail merge is in test mode', async () => {
        await boot({ status: 'test', listType: 'mail_merge', merge: true, fetch: () => jsonResponse(preview()) });

        expect(fetch.mock.calls[0][0]).toBe('/mass-mail/7/merge-preview');
        expect(document.getElementById('mm-merge-preview-position').textContent)
            .toBe('Ligne 2 du fichier · 1 / 2');
        expect(document.getElementById('mm-merge-preview-subject').textContent).toBe('Camp Kaa');
        expect(document.getElementById('mm-merge-preview-body').innerHTML).toBe('<p>Cher Kaa</p>');
    });

    /**
     * The recipient fills the message header's « À : », so it is the
     * recipient and nothing else — no « Destinataire : » prefix, no
     * parenthesised file line. Which line of the file this is belongs to
     * the position indicator, which is where a reader looks for it.
     */
    it('puts the recipient alone in the header, and the file line in the indicator', async () => {
        await boot({ status: 'test', listType: 'mail_merge', merge: true, fetch: () => jsonResponse(preview()) });

        expect(document.getElementById('mm-merge-preview-recipient').textContent)
            .toBe('kaa@example.test');
    });

    /**
     * A line with two addresses is two messages, each to one of them
     * (issue #999, screen 4): the second address is never in the « À : »
     * beside the first, it is said beneath it, separately.
     */
    it('names the line\'s other addresses beneath the « À : », as separate messages', async () => {
        await boot({
            status: 'test',
            listType: 'mail_merge',
            merge: true,
            fetch: () => jsonResponse(preview({
                recipient_label: 'papa@example.test',
                recipient_note: 'et séparément à maman@example.test — 2 messages, adresses connues de Kaa (Tiers)',
            })),
        });

        expect(document.getElementById('mm-merge-preview-recipient').textContent).toBe('papa@example.test');
        expect(document.getElementById('mm-merge-preview-recipient-note').textContent)
            .toBe('et séparément à maman@example.test — 2 messages, adresses connues de Kaa (Tiers)');
    });

    /**
     * In test mode the publipostage screen drops the composition form
     * entirely, so this script now runs on a page with no
     * #mm-compose-form in it. It used to bail out on exactly that
     * condition — which would have left the preview, the row navigation
     * and the send confirmation dead on the one screen that needs them.
     */
    it('still previews on a page that has no composition form at all', async () => {
        await boot({
            status: 'test',
            listType: 'mail_merge',
            merge: true,
            composition: false,
            fetch: () => jsonResponse(preview()),
        });

        expect(document.getElementById('mm-compose-form')).toBeNull();
        expect(fetch.mock.calls[0][0]).toBe('/mass-mail/7/merge-preview');
        expect(document.getElementById('mm-merge-preview-subject').textContent).toBe('Camp Kaa');
    });

    /**
     * The test send carries the previewed row's values. A preview showing
     * row 2 while the hidden offset still said 0 would send somebody
     * else's personalisation, and nothing on screen would say so.
     */
    it('keeps the test send in step with the row on screen', async () => {
        await boot({
            status: 'test',
            listType: 'mail_merge',
            merge: true,
            fetch: (url) => jsonResponse(
                String(url).endsWith('offset=1') ? preview({ offset: 1, recipient_label: 'baloo@example.test' }) : preview()
            ),
        });
        expect(document.getElementById('mm-merge-offset').value).toBe('0');

        document.getElementById('mm-merge-next-btn').click();
        await settle();

        expect(document.getElementById('mm-merge-offset').value).toBe('1');
        expect(document.getElementById('mm-merge-preview-recipient').textContent)
            .toContain('baloo@example.test');
    });

    it('says why the preview was refused instead of showing an empty one', async () => {
        await boot({
            status: 'test',
            listType: 'mail_merge',
            merge: true,
            fetch: () => jsonResponse({ success: false, error: "Importée par quelqu'un d'autre." }),
        });

        const box = document.getElementById('mm-merge-preview-warnings');
        expect(box.classList.contains('d-none')).toBe(false);
        expect(box.textContent).toBe("Importée par quelqu'un d'autre.");
    });

    it('names an unknown variable rather than letting the braces reach a mailbox', async () => {
        await boot({
            status: 'test',
            listType: 'mail_merge',
            merge: true,
            fetch: () => jsonResponse(preview({ unknown_tokens: ['Prenom'], missing_values: ['Montant'] })),
        });

        const warnings = document.getElementById('mm-merge-preview-warnings');
        expect(warnings.classList.contains('d-none')).toBe(false);
        expect(warnings.textContent).toContain('{{Prenom}}');
        expect(warnings.textContent).toContain('Montant');
    });

    /**
     * The random opening row created a window this page did not have
     * before: `#mm-merge-offset` reads 0 until the first preview
     * resolves, so a « Envoyer le test » clicked in it would send line 1
     * — precisely the line this screen stopped opening on — while the
     * page promises the row displayed in the preview, and none is
     * displayed yet. Before the offset was random the two agreed by
     * accident.
     */
    it('refuses the test send until the first preview has actually landed', async () => {
        await boot({
            status: 'test',
            listType: 'mail_merge',
            merge: true,
            // A fetch that never answers: the page is left in exactly the
            // window the guard exists for.
            fetch: () => new Promise(() => {}),
        });

        expect(document.getElementById('mm-test-send-btn').disabled).toBe(true);
        expect(document.getElementById('mm-merge-prev-btn').disabled).toBe(true);
        expect(document.getElementById('mm-merge-next-btn').disabled).toBe(true);
    });

    it('lets the test send go as soon as a row is on screen', async () => {
        await boot({ status: 'test', listType: 'mail_merge', merge: true, fetch: () => jsonResponse(preview()) });

        expect(document.getElementById('mm-test-send-btn').disabled).toBe(false);
        // And the offset now names the row that is showing, which is the
        // whole point of having waited.
        expect(document.getElementById('mm-merge-offset').value).toBe('0');
    });

    /**
     * A preview that cannot be had leaves a visibly empty box, and
     * refusing the test send for good over one failed fetch would be a
     * worse answer than the one that stood here before the guard.
     */
    it('gives the controls back when the preview cannot be loaded at all', async () => {
        await boot({
            status: 'test',
            listType: 'mail_merge',
            merge: true,
            fetch: () => jsonResponse({ success: false, error: 'Audience purgée.' }),
        });

        expect(document.getElementById('mm-test-send-btn').disabled).toBe(false);
    });

    /**
     * The guard belongs to the publipostage preview, not to test mode: an
     * ordinary list has no preview to wait for, and its test send must
     * stay available from the first paint.
     */
    it('never locks the test send of a list that has no preview', async () => {
        await boot({ status: 'test', listType: 'default_section', merge: false });

        expect(document.getElementById('mm-test-send-btn').disabled).toBe(false);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('does not ask for a preview when the email is still a draft', async () => {
        await boot({ status: 'draft', listType: 'mail_merge', merge: true });

        expect(fetch).not.toHaveBeenCalled();
    });
});

describe('mass-mail-compose.js: inserting a merge variable', () => {
    it('writes the token into the subject when the caret was there', async () => {
        await boot({ listType: 'mail_merge' });
        const subject = document.getElementById('mm-subject');
        subject.value = 'Camp ';
        subject.setSelectionRange(5, 5);
        subject.dispatchEvent(new Event('focus'));

        document.querySelector('.mm-variable-item').dispatchEvent(new Event('click', { bubbles: true }));

        expect(subject.value).toBe('Camp {{Prénom}}');
    });

    it('writes it into the body through execCommand when the caret was there', async () => {
        await boot({ listType: 'mail_merge' });
        document.getElementById('mm-body-content').dispatchEvent(new Event('focus'));

        document.querySelector('.mm-variable-item').dispatchEvent(new Event('click', { bubbles: true }));

        expect(document.execCommand).toHaveBeenCalledWith('insertText', false, '{{Prénom}}');
    });
});

describe('mass-mail-compose.js: importing the audience file', () => {
    it('attaches the imported audience to the form without leaving the page', async () => {
        await boot({ listType: 'mail_merge' });
        global.fetch = vi.fn((url) => jsonResponse(
            String(url).startsWith('/mass-mail/audiences/')
                ? { success: true, audience: { id: 12, columns: ['Prénom'], filename: 'camp.xlsx', sheet_name: 'F1', row_count: 2 }, sample: { 'Prénom': 'Kaa' } }
                : { success: true, audience: { id: 12, filename: 'camp.xlsx', sheet_name: 'F1', columns: ['Prénom'], row_count: 2 }, warnings: [] }
        ));

        chooseFile('camp.xlsx');
        await settle();

        expect(document.getElementById('mm-audience-id').value).toBe('12');
        expect(document.getElementById('mm-merge-filename').textContent).toBe('camp.xlsx');
        expect(document.getElementById('mm-merge-info-state').classList.contains('d-none')).toBe(false);
        expect(document.getElementById('mm-variable-menu').textContent).toContain('Kaa');
    });

    /**
     * All-or-nothing: a refused file names every offending line at once,
     * and nothing is attached.
     */
    it('reports every refused line and attaches nothing', async () => {
        await boot({ listType: 'mail_merge' });
        global.fetch = vi.fn(() => jsonResponse({ success: false, errors: ['Ligne 2 : adresse invalide.', 'Ligne 3 : Tiers inconnu.'] }));

        chooseFile('bad.xlsx');
        await settle();

        const box = document.getElementById('mm-merge-error');
        expect(box.classList.contains('d-none')).toBe(false);
        expect(box.textContent).toContain('Ligne 2 : adresse invalide.');
        expect(box.textContent).toContain('Ligne 3 : Tiers inconnu.');
        expect(document.getElementById('mm-audience-id').value).toBe('');
    });

    it('says the file never reached the server rather than calling it refused', async () => {
        await boot({ listType: 'mail_merge' });
        global.fetch = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));

        chooseFile('camp.xlsx');
        await settle();

        expect(document.getElementById('mm-merge-chosen').textContent)
            .toBe('Erreur réseau : « camp.xlsx » n\'a pas été importé.');
        expect(document.getElementById('mm-merge-error').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('mm-audience-id').value).toBe('');
    });

    it('escapes a column name that would otherwise open markup of its own', async () => {
        await boot({ listType: 'mail_merge' });
        global.fetch = vi.fn(() => jsonResponse({
            success: true,
            audience: { id: 12, filename: 'camp.xlsx', sheet_name: 'F1', columns: ['<img src=x onerror=alert(1)>'], row_count: 1 },
            warnings: [],
        }));

        chooseFile('camp.xlsx');
        await settle();

        expect(document.querySelector('#mm-merge-columns img')).toBeNull();
        expect(document.getElementById('mm-merge-columns').textContent).toContain('<img src=x onerror=alert(1)>');
    });

    // A fixed light pair stays white in the dark theme (issue #645).
    it('draws the column badges in colours that follow the theme', async () => {
        await boot({ listType: 'mail_merge' });
        global.fetch = vi.fn(() => jsonResponse({
            success: true,
            audience: { id: 12, filename: 'camp.xlsx', sheet_name: 'F1', columns: ['Nom'], row_count: 1 },
            warnings: [],
        }));

        chooseFile('camp.xlsx');
        await settle();

        const badge = document.querySelector('#mm-merge-columns .badge');
        expect(badge).not.toBeNull();
        expect(badge.classList.contains('text-bg-light')).toBe(false);
        expect(badge.classList.contains('bg-body-secondary')).toBe(true);
    });
});
