// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP server,
// no MySQL, no network: fetch is mocked throughout. Exercises the REAL
// implementation in public/assets/js/setup.js (imported below, never
// reimplemented here) — the first-run installer wizard, which until this
// file existed was the largest first-party script with no test of any
// kind: if it breaks, a new ScoutMagic install cannot be created.
//
// The script is one IIFE that reads its whole DOM at import time and
// assumes the setup page's fixed skeleton (no per-element guards for the
// core controls) — so every scenario builds the full skeleton and
// re-imports (vi.resetModules() + dynamic import), the same pattern as
// tests/js/maintenance.test.js.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

function el(html) {
    const div = document.createElement('div');
    div.innerHTML = html.trim();
    return div.firstElementChild;
}

function jsonResponse(data) {
    return Promise.resolve({ json: () => Promise.resolve(data) });
}

/** Let the fetch().then() chains of the script settle. */
async function settle() {
    await Promise.resolve();
    await Promise.resolve();
    await Promise.resolve();
}

/**
 * The setup page's skeleton — every element the script dereferences
 * unconditionally, plus the optional sections the scenarios drive.
 *
 * `cronState` defaults to 'active' so the scenarios about the DATABASE
 * gate are not silently also testing the cron gate — the cron scenarios
 * below set it explicitly.
 *
 * **`initialized` is ONE flag, and it gates five blocks.** The template
 * asks for the send mode and the relay, the mail identity, the DKIM key,
 * the test message and the DNS panel behind the same
 * `{% if not is_initialized %}` that sets `data-initialized`: all five
 * left this page for « Courrier sortant » with issue #336. This stub used
 * to spell two of those gates `options.installed`, a name no caller ever
 * passed and the JSDoc never mentioned — so it modelled pages the
 * template cannot serve, in both directions, and the tests written
 * against them proved nothing (issue #546). The last describe in this
 * file now reads the template and compares the two, id by id, so the
 * copy cannot drift again in silence.
 *
 * `restoreMode` adds the deposited-archive cards (#719), which the template
 * renders only while an archive waits on the server — under a condition of
 * its own, so the two default pages compared below never carry them.
 *
 * @param {{ initialized?: boolean, installAction?: string, cronState?: string, restoreMode?: boolean }} [options]
 */
function buildDom(options = {}) {
    document.body.innerHTML = `
        ${options.initialized ? '' : `
        <div class="alert alert-warning d-none" id="setup-insecure-warning" role="alert">Pas en HTTPS</div>`}
        <form id="setup-form" data-initialized="${options.initialized ? '1' : '0'}">
            ${options.restoreMode ? `
            <input type="password" id="deposited-passphrase" value="">
            <button type="button" id="btn-deposited-check">Vérifier la phrase de passe</button>
            <span id="deposited-check-spinner" class="d-none"></span>
            <span id="deposited-check-result"></span>
            <button type="button" id="btn-deposited-discard">Abandonner cette sauvegarde</button>
            <button type="button" id="btn-deposited-restore" disabled>Restaurer cette sauvegarde</button>
            <span id="deposited-restore-spinner" class="d-none"></span>
            <span id="deposited-restore-result"></span>
            <output id="deposited-restore-progress" class="d-none"></output>` : ''}
            <input type="hidden" name="_csrf_token" value="setup-tok">
            <input id="db_host" value="127.0.0.1">
            <input id="db_port" value="3306">
            <input id="db_name" value="scoutmagic">
            <input id="db_user" value="root">
            <input id="db_password" value="secret">
            ${options.initialized ? '' : `
            <select id="mail_mode">
                <option value="local" selected>local</option>
                <option value="smtp">smtp</option>
            </select>
            <div id="smtp-fields" style="display:none;">
                <input id="smtp_host" value="smtp.example.be">
                <input id="smtp_port" value="587">
                <input id="smtp_user" value="mailer">
                <input id="smtp_password" value="mailpass">
            </div>`}
            ${options.initialized ? '' : `
            <input id="mail_from_address" value="unite@exemple.be">
            <input id="mail_from_name" value="Unité">
            <input id="dkim_selector" value="scoutmagic">
            <input id="dmarc_report_email" value="">`}
            <input id="short_name" value="unite">
            <button type="button" id="btn-test-db"${options.installAction ? ` data-action="${options.installAction}"` : ''}>Tester</button>
            <span id="db-spinner" class="d-none"></span>
            <div id="db-test-result"></div>
            ${options.initialized ? '' : `
            <div id="db-not-empty-warning" class="d-none">
                <span id="db-not-empty-count"></span>
                <button type="button" id="btn-backup-empty-db">Sauvegarder et vider</button>
                <span id="backup-empty-spinner" class="d-none"></span>
                <div id="backup-empty-result"></div>
                <button type="button" id="btn-empty-without-backup" class="d-none">Vider sans sauvegarde</button>
            </div>`}
            ${options.initialized ? '' : `
            <div id="dkim-key-section">
                <button type="button" id="btn-generate-dkim">Générer</button>
                <span id="dkim-gen-spinner" class="d-none"></span>
                <div id="dkim-gen-result"></div>
            </div>
            <input id="test_email_recipient" value="">
            <button type="button" id="btn-test-email">Tester l'email</button>
            <span id="email-spinner" class="d-none"></span>
            <div id="email-test-result"></div>`}
            ${options.initialized ? '' : `
            <button type="button" id="btn-check-dns">Vérifier DNS</button>
            <span id="dns-spinner" class="d-none"></span>
            <div id="dns-records"></div>`}
            <span id="cron-status-chip" class="badge text-bg-secondary" data-initial-state="${options.cronState || 'active'}">Vérification…</span>
            <button type="button" id="btn-save" disabled>Enregistrer</button>
            <div id="save-hint">Testez d'abord la connexion.</div>
            ${options.initialized ? '' : `
            <div id="cron-save-hint" class="d-none">Aucune tâche cron n'a encore été détectée.</div>`}
        </form>
        ${options.initialized ? '' : `
        <div id="portable-restore-card">
            <input type="file" id="portable-file">
            <input type="password" id="portable-passphrase" value="">
            <button type="button" id="btn-portable-restore" disabled>Restaurer cette sauvegarde</button>
            <span id="portable-spinner" class="d-none"></span>
            <span id="portable-restore-result"></span>
            <output id="portable-progress" class="d-none"></output>
        </div>`}
    `;
}

/**
 * Puts a file on the (read-only) file input, the way the browser would.
 */
function attachFile(id, name, size) {
    const file = new File(['x'], name, { type: 'application/zip' });
    Object.defineProperty(file, 'size', { value: size });
    Object.defineProperty(document.getElementById(id), 'files', {
        value: [file],
        configurable: true,
    });
}

async function boot(options) {
    buildDom(options);
    vi.resetModules();
    await import('../../public/assets/js/setup.js');
}

beforeEach(() => {
    vi.restoreAllMocks();
    document.body.innerHTML = '';
    global.fetch = vi.fn();
    // The shared confirmation, stubbed: the installer's one destructive
    // button must ask before it empties anything.
    window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
    // The shared chunked uploader is absent unless a test provides one:
    // left over from a previous case it would silently reroute another
    // test's upload.
    delete window.ScoutMagicChunkedUpload;
});

describe('setup.js: SMTP fields visibility', () => {
    it('hides the SMTP block in local mode and reveals it when smtp is picked', async () => {
        await boot();
        const smtpFields = document.getElementById('smtp-fields');
        expect(smtpFields.style.display).toBe('none');

        const mode = /** @type {HTMLSelectElement} */ (document.getElementById('mail_mode'));
        mode.value = 'smtp';
        mode.dispatchEvent(new Event('change'));
        expect(smtpFields.style.display).toBe('block');

        mode.value = 'local';
        mode.dispatchEvent(new Event('change'));
        expect(smtpFields.style.display).toBe('none');
    });
});

// The failure this whole block exists for is the silent one: the
// reference installation ran for days on a crontab entry that executed
// nothing, and no page said so. A first install must not be able to
// complete that way.
describe('setup.js: the cron gate', () => {
    // The five-second poll is driven, never waited on.
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('keeps the install locked, with its own explanation, while no cron has been detected', async () => {
        await boot({ cronState: 'never' });

        const chip = document.getElementById('cron-status-chip');
        expect(chip.textContent).toContain('Jamais détecté');
        expect(chip.className).toContain('text-bg-danger');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(true);
        expect(document.getElementById('cron-save-hint').classList.contains('d-none')).toBe(false);
    });

    it('says "plus vu" rather than "jamais" for a cron that used to run', async () => {
        fetch.mockReturnValue(jsonResponse({ state: 'stale', seconds_since_heartbeat: 5400 }));
        await boot({ cronState: 'never' });

        // The poll, driven directly rather than by waiting five seconds.
        vi.advanceTimersByTime(5000);
        await settle();

        expect(document.getElementById('cron-status-chip').textContent).toContain('Plus vu depuis 1 h');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(true);
    });

    it('turns green and releases the install once a poll reports an active cron', async () => {
        fetch.mockReturnValue(jsonResponse({ state: 'active', seconds_since_heartbeat: 12 }));
        await boot({ cronState: 'never' });

        vi.advanceTimersByTime(5000);
        await settle();

        const chip = document.getElementById('cron-status-chip');
        expect(fetch.mock.calls[0][0]).toBe('/setup/cron-status');
        expect(chip.textContent).toContain('Actif — dernier passage il y a 12 s');
        expect(chip.className).toContain('text-bg-success');
        expect(document.getElementById('cron-save-hint').classList.contains('d-none')).toBe(true);
        // The DATABASE gate is still in force — the two are independent.
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(true);
    });

    it('never blocks an already-configured site, whatever the cron says', async () => {
        await boot({ initialized: true, cronState: 'never' });

        // /setup doubles as « Installation & serveur »: refusing to save a
        // database password over a three-minute cron hiccup would be worse
        // than the problem being prevented. Same asymmetry server-side.
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(false);
        expect(document.getElementById('cron-status-chip').textContent).toContain('Jamais détecté');
        // `#cron-save-hint` is not read here, because this page has not got
        // one: the hint explains a Save button the cron is holding shut,
        // which only ever happens during first run. The script guards its
        // absence (`if (cronSaveHint)`); the stub used to render it anyway,
        // so this assertion had been reading an element the real page drops
        // (issue #546).
        expect(document.getElementById('cron-save-hint')).toBeNull();
    });

    it('keeps the last known verdict when a poll fails, rather than flipping red on a dropped request', async () => {
        // A rejection created lazily, per call: a single pre-built
        // rejected promise is already unhandled by the time the poll fires.
        fetch.mockImplementation(() => Promise.reject(new Error('offline')));
        await boot({ cronState: 'active' });

        vi.advanceTimersByTime(5000);
        await settle();

        expect(document.getElementById('cron-status-chip').className).toContain('text-bg-success');
    });
});

describe('setup.js: save gating on the DB test', () => {
    it('keeps Save locked on a fresh install until the database test passed', async () => {
        await boot();
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(true);
        expect(document.getElementById('save-hint').style.display).not.toBe('none');
    });

    it('unlocks Save from the start on an already-initialized instance', async () => {
        await boot({ initialized: true });
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(false);
        expect(document.getElementById('save-hint').style.display).toBe('none');
    });

    it('posts the five connection fields as FormData and unlocks Save on success', async () => {
        fetch.mockReturnValue(jsonResponse({ success: true }));
        await boot();

        document.getElementById('btn-test-db').click();
        await settle();

        expect(fetch).toHaveBeenCalledTimes(1);
        const [url, init] = fetch.mock.calls[0];
        expect(url).toBe('/setup/test-db');
        expect(init.method).toBe('POST');
        const body = /** @type {FormData} */ (init.body);
        expect(body.get('_csrf_token')).toBe('setup-tok');
        expect(body.get('db_host')).toBe('127.0.0.1');
        expect(body.get('db_name')).toBe('scoutmagic');
        expect(body.get('db_password')).toBe('secret');

        expect(document.getElementById('db-test-result').textContent).toContain('Connexion réussie');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(false);
    });

    it('uses the button\'s data-action override (the first-run install endpoint) and reports the migration', async () => {
        fetch.mockReturnValue(jsonResponse({ success: true, migrated: true, statements_executed: 42, table_count: 17 }));
        await boot({ installAction: '/setup/install-database' });

        document.getElementById('btn-test-db').click();
        await settle();

        expect(fetch.mock.calls[0][0]).toBe('/setup/install-database');
        expect(document.getElementById('db-test-result').textContent).toContain('Base de données installée');
        expect(document.getElementById('db-test-result').textContent).toContain('42 instructions');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(false);
    });

    // Issue #2138: this same step before a reload, or a full reset.
    it('says that an installed and empty database is taken over as it is', async () => {
        fetch.mockReturnValue(jsonResponse({ success: true, migrated: true, statements_executed: 0, table_count: 17 }));
        await boot({ installAction: '/setup/install-database' });

        document.getElementById('btn-test-db').click();
        await settle();

        expect(document.getElementById('db-test-result').textContent).toContain('reprise telle quelle (17 tables)');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(false);
    });

    it('re-locks Save and shows the failure when the test fails', async () => {
        fetch.mockReturnValue(jsonResponse({ success: false, message: 'Accès refusé.' }));
        await boot();

        document.getElementById('btn-test-db').click();
        await settle();

        expect(document.getElementById('db-test-result').textContent).toContain('Accès refusé.');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(true);
        expect(document.getElementById('save-hint').style.display).toBe('block');
    });
});

describe('setup.js: a server message is text, never markup (issue #1120)', () => {
    // The messages can carry what the server got back from MySQL or the
    // mail relay, so they are escaped like every other value this file
    // interpolates into innerHTML.
    it('shows a failing database message literally', async () => {
        fetch.mockReturnValue(jsonResponse({ success: false, message: '<img src=x>refusé' }));
        await boot();

        document.getElementById('btn-test-db').click();
        await settle();

        const result = document.getElementById('db-test-result');
        expect(result.textContent).toContain('<img src=x>refusé');
        expect(result.querySelector('img')).toBeNull();
    });

    it('shows a failing backup message literally', async () => {
        fetch.mockReturnValue(jsonResponse({ success: false, message: '<img src=x>mysqldump', backup_failed: true }));
        await boot();

        document.getElementById('btn-backup-empty-db').click();
        await settle();

        const result = document.getElementById('backup-empty-result');
        expect(result.textContent).toContain('<img src=x>mysqldump');
        expect(result.querySelector('img')).toBeNull();
    });

    it('shows a failing mail test message literally', async () => {
        fetch.mockReturnValue(jsonResponse({ success: false, message: '<b>relais refusé</b>' }));
        await boot();

        /** @type {HTMLInputElement} */ (document.getElementById('test_email_recipient')).value = 'moi@exemple.be';
        document.getElementById('btn-test-email').click();
        await settle();

        const result = document.getElementById('email-test-result');
        expect(result.textContent).toContain('<b>relais refusé</b>');
        expect(result.querySelector('b')).toBeNull();
    });

    it('shows a failing DKIM generation message literally', async () => {
        fetch.mockReturnValue(jsonResponse({ success: false, message: '<b>openssl absent</b>' }));
        await boot();

        document.getElementById('btn-generate-dkim').click();
        await settle();

        const result = document.getElementById('dkim-gen-result');
        expect(result.textContent).toContain('<b>openssl absent</b>');
        expect(result.querySelector('b')).toBeNull();
    });

    it('keeps a generated public key inside its value attribute', async () => {
        fetch.mockReturnValue(jsonResponse({ success: true, public_key: 'p=MIIB" autofocus onfocus="x' }));
        await boot();

        document.getElementById('btn-generate-dkim').click();
        await settle();

        const display = /** @type {HTMLInputElement} */ (document.getElementById('dkim-pubkey-display'));
        expect(display.value).toBe('p=MIIB" autofocus onfocus="x');
        expect(display.hasAttribute('onfocus')).toBe(false);
    });

    it('shows a mail test message literally', async () => {
        fetch.mockReturnValue(jsonResponse({ success: true, message: '<b>envoyé</b>' }));
        await boot();

        /** @type {HTMLInputElement} */ (document.getElementById('test_email_recipient')).value = 'moi@exemple.be';
        document.getElementById('btn-test-email').click();
        await settle();

        const result = document.getElementById('email-test-result');
        expect(result.textContent).toContain('<b>envoyé</b>');
        expect(result.querySelector('b')).toBeNull();
    });
});

describe('setup.js: non-empty database barrier', () => {
    it('blocks Save and reveals the backup-and-empty warning when tables already exist', async () => {
        fetch.mockReturnValue(jsonResponse({ success: true, has_existing_tables: true, table_count: 12 }));
        await boot();

        document.getElementById('btn-test-db').click();
        await settle();

        expect(document.getElementById('db-not-empty-warning').classList.contains('d-none')).toBe(false);
        expect(document.getElementById('db-not-empty-count').textContent).toBe('12 tables');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(true);
    });

    it('backs up, downloads, and chains straight into the install once the base is emptied', async () => {
        fetch
            .mockReturnValueOnce(jsonResponse({ success: true, table_count: 12, download_url: '/setup/download-backup' }))
            .mockReturnValueOnce(jsonResponse({ success: true }));
        await boot();

        // The script triggers the download through a temporary
        // <a download> — intercepted here both to assert it and because
        // jsdom would otherwise try (and loudly fail) to navigate.
        const downloadClicks = [];
        vi.spyOn(window.HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
            downloadClicks.push({ href: this.getAttribute('href'), download: this.hasAttribute('download') });
        });

        document.getElementById('btn-backup-empty-db').click();
        await settle();

        expect(downloadClicks).toEqual([{ href: '/setup/download-backup', download: true }]);

        expect(fetch.mock.calls[0][0]).toBe('/setup/backup-and-empty-db');
        const body = /** @type {FormData} */ (fetch.mock.calls[0][1].body);
        expect(body.get('db_name')).toBe('scoutmagic');
        expect(body.get('force_without_backup')).toBeNull();

        expect(document.getElementById('backup-empty-result').textContent).toContain('Sauvegarde téléchargée');
        // The chained install is the second fetch — no extra click needed.
        expect(fetch).toHaveBeenCalledTimes(2);
        expect(fetch.mock.calls[1][0]).toBe('/setup/test-db');
    });

    it('only offers "empty without backup" when the BACKUP step is what failed', async () => {
        fetch.mockReturnValue(jsonResponse({ success: false, message: 'mysqldump indisponible.', backup_failed: true }));
        await boot();

        document.getElementById('btn-backup-empty-db').click();
        await settle();

        const emptyAnyway = document.getElementById('btn-empty-without-backup');
        expect(emptyAnyway.classList.contains('d-none')).toBe(false);
        expect(/** @type {HTMLButtonElement} */ (emptyAnyway).disabled).toBe(false);
    });

    it('the destructive "empty without backup" asks the shared confirmation first, and a refusal sends nothing', async () => {
        await boot();
        document.getElementById('btn-empty-without-backup').classList.remove('d-none');

        window.ScoutMagicConfirm.ask.mockResolvedValue(false);
        document.getElementById('btn-empty-without-backup').click();
        await vi.waitFor(() => expect(window.ScoutMagicConfirm.ask).toHaveBeenCalled());
        await settle();
        expect(fetch).not.toHaveBeenCalled();

        window.ScoutMagicConfirm.ask.mockResolvedValue(true);
        fetch
            .mockReturnValueOnce(jsonResponse({ success: true, backup_skipped: true, table_count: 12 }))
            .mockReturnValueOnce(jsonResponse({ success: true }));
        document.getElementById('btn-empty-without-backup').click();
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
        await settle();

        // Asked in French, with a button naming what it does, and asked
        // BEFORE the request that empties the database.
        expect(window.ScoutMagicConfirm.ask).toHaveBeenLastCalledWith(expect.objectContaining({
            message: 'Vider la base de données SANS sauvegarde ? Les données actuellement en base seront définitivement perdues.',
            confirmLabel: 'Vider sans sauvegarde',
        }));
        const body = /** @type {FormData} */ (fetch.mock.calls[0][1].body);
        expect(body.get('force_without_backup')).toBe('1');
        expect(document.getElementById('backup-empty-result').textContent).toContain('SANS sauvegarde');
    });
});

describe('setup.js: test email', () => {
    it('refuses an empty recipient without touching the network', async () => {
        await boot();
        document.getElementById('btn-test-email').click();
        await settle();

        expect(fetch).not.toHaveBeenCalled();
        expect(document.getElementById('email-test-result').textContent).toContain('Veuillez entrer une adresse email.');
    });

    it('sends every mail setting with the recipient, so the uninitialized flow can test unsaved values', async () => {
        fetch.mockReturnValue(jsonResponse({ success: true, message: 'Email envoyé.' }));
        await boot();

        /** @type {HTMLInputElement} */ (document.getElementById('test_email_recipient')).value = 'moi@exemple.be';
        document.getElementById('btn-test-email').click();
        await settle();

        const body = /** @type {FormData} */ (fetch.mock.calls[0][1].body);
        expect(fetch.mock.calls[0][0]).toBe('/setup/test-email');
        expect(body.get('recipient')).toBe('moi@exemple.be');
        expect(body.get('mail_mode')).toBe('local');
        expect(body.get('smtp_host')).toBe('smtp.example.be');
        expect(body.get('dkim_selector')).toBe('scoutmagic');
        expect(document.getElementById('email-test-result').textContent).toContain('Email envoyé.');
    });

});

describe('setup.js: DKIM generation', () => {
    it('rebuilds the key section in place with the public key and its copy button', async () => {
        fetch.mockReturnValue(jsonResponse({ success: true, public_key: 'v=DKIM1; p=MIIB' }));
        await boot();

        document.getElementById('btn-generate-dkim').click();
        await settle();

        const display = /** @type {HTMLInputElement} */ (document.getElementById('dkim-pubkey-display'));
        expect(display.value).toBe('v=DKIM1; p=MIIB');
        expect(document.querySelector('#dkim-key-section .btn-copy-value')).not.toBeNull();
        expect(document.getElementById('dkim-key-section').textContent).toContain('scoutmagic');
    });

});

describe('setup.js: DNS check', () => {
    it('asks for the sender address and selector before ever fetching', async () => {
        await boot();
        /** @type {HTMLInputElement} */ (document.getElementById('mail_from_address')).value = 'pas-un-email';

        document.getElementById('btn-check-dns').click();
        await settle();

        expect(fetch).not.toHaveBeenCalled();
        expect(document.getElementById('dns-records').textContent)
            .toContain("Veuillez remplir l'adresse d'expédition et le sélecteur DKIM.");
    });

    it('renders the three records with copyable short names, and attribute-escapes the values', async () => {
        fetch.mockReturnValue(jsonResponse({
            spf: { exists: true, expected: 'v=spf1 a mx ~all' },
            // A value carrying a double quote must survive the trip into a
            // value="..." attribute — the escapeAttr() path.
            dkim: { exists: false, expected: 'v=DKIM1; p="AAA"' },
            dmarc: { exists: false, expected: 'v=DMARC1; p=none; rua=mailto:unite@exemple.be' },
        }));
        await boot();
        /** @type {HTMLInputElement} */ (document.getElementById('dmarc_report_email')).value = 'unite@exemple.be';

        document.getElementById('btn-check-dns').click();
        await settle();

        const [url] = fetch.mock.calls[0];
        expect(url).toContain('/setup/dns?');
        expect(url).toContain('domain=exemple.be');
        expect(url).toContain('selector=scoutmagic');

        const records = document.getElementById('dns-records');
        const inputs = Array.from(records.querySelectorAll('input'));
        expect(inputs.map((input) => input.value)).toContain('scoutmagic._domainkey');
        expect(inputs.map((input) => input.value)).toContain('v=DKIM1; p="AAA"');
        expect(records.textContent).toContain('_dmarc');
    });

    it('tells the operator to generate the DKIM key first when the server says it is missing', async () => {
        fetch.mockReturnValue(jsonResponse({
            spf: { exists: true, expected: 'v=spf1 a mx ~all' },
            dkim: { key_missing: true },
            dmarc: { exists: false, expected: 'v=DMARC1; p=none' },
        }));
        await boot();

        document.getElementById('btn-check-dns').click();
        await settle();

        expect(document.getElementById('dns-records').textContent).toContain('Générez d\'abord la clé DKIM');
    });

    it('marks DMARC optional (no DNS edit pushed) when no report address was given', async () => {
        fetch.mockReturnValue(jsonResponse({
            spf: { exists: true, expected: 'v=spf1 a mx ~all' },
            dkim: { exists: true, expected: 'v=DKIM1; p=AAA' },
            dmarc: { exists: false, expected: 'v=DMARC1; p=none', actual: 'v=DMARC1; p=reject' },
        }));
        await boot();

        document.getElementById('btn-check-dns').click();
        await settle();

        const records = document.getElementById('dns-records').textContent;
        expect(records).toContain('Aucune adresse de rapport DMARC');
        expect(records).toContain('v=DMARC1; p=reject');
    });
});

describe('setup.js: copy buttons', () => {
    it('copies through the delegated handler, falling back to execCommand outside a secure context', async () => {
        await boot();
        document.getElementById('dns-records').innerHTML = `
            <div class="input-group">
                <input type="text" value="v=spf1 a mx ~all" readonly>
                <button type="button" class="btn-copy-value">Copier</button>
            </div>
        `;

        const execCommand = vi.fn(() => true);
        document.execCommand = execCommand;

        const button = document.querySelector('.btn-copy-value');
        button.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await settle();

        expect(execCommand).toHaveBeenCalledWith('copy');
        expect(button.textContent).toBe('Copié !');
    });
});

describe('setup.js: restoring from a portable backup', () => {
    // The database has to be installed first: the restore writes over it,
    // and the operator must have seen that it was empty. So the button
    // stays inert until that step has actually succeeded.
    it('leaves the button disabled until the database step has passed', async () => {
        await boot({ installAction: '/setup/install-database' });

        attachFile('portable-file', 'sauvegarde.zip', 1024);
        document.getElementById('portable-file').dispatchEvent(new Event('change'));
        document.getElementById('portable-passphrase').value = 'quatre mots parfaitement ordinaires';
        document.getElementById('portable-passphrase').dispatchEvent(new Event('input'));

        expect(document.getElementById('btn-portable-restore').disabled).toBe(true);
    });

    /**
     * **The sequence that was broken: fill the form, THEN install.**
     *
     * The first version refreshed this button from a timer fired at click
     * time, before the database request had settled. An operator who chose
     * the archive and typed the passphrase first therefore watched a
     * successful install leave the restore button disabled, with nothing
     * to do but touch an input again.
     */
    it('enables the restore button when the archive was chosen before the database was installed', async () => {
        await boot({ installAction: '/setup/install-database' });

        attachFile('portable-file', 'sauvegarde.zip', 1024);
        document.getElementById('portable-file').dispatchEvent(new Event('change'));
        document.getElementById('portable-passphrase').value = 'quatre mots parfaitement ordinaires';
        document.getElementById('portable-passphrase').dispatchEvent(new Event('input'));

        expect(document.getElementById('btn-portable-restore').disabled).toBe(true);

        global.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ success: true, migrated: true, table_count: 40, statements_executed: 40 }),
        }));
        document.getElementById('btn-test-db').click();
        await settle();

        expect(document.getElementById('btn-portable-restore').disabled).toBe(false);
    });

    async function readyToRestore() {
        global.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ success: true, migrated: true, table_count: 40, statements_executed: 40 }),
        }));
        await boot({ installAction: '/setup/install-database' });

        document.getElementById('btn-test-db').click();
        await settle();

        attachFile('portable-file', 'sauvegarde.zip', 1024);
        document.getElementById('portable-file').dispatchEvent(new Event('change'));
        document.getElementById('portable-passphrase').value = 'quatre mots parfaitement ordinaires';
        document.getElementById('portable-passphrase').dispatchEvent(new Event('input'));
    }

    it('enables the button once the database is installed and both fields are filled', async () => {
        await readyToRestore();

        expect(document.getElementById('btn-portable-restore').disabled).toBe(false);
    });

    /**
     * The database credentials travel with the request, and that is the
     * whole point: they are the ones the restore keeps (D5), against the
     * ones the archive carries.
     */
    it('posts the passphrase and the database credentials of THIS machine', async () => {
        await readyToRestore();

        const calls = [];
        global.fetch = vi.fn((url, init) => {
            calls.push({ url, body: init.body });
            return Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) });
        });

        document.getElementById('btn-portable-restore').click();
        await settle();

        expect(calls).toHaveLength(1);
        expect(calls[0].url).toBe('/setup/restore-portable');
        expect(calls[0].body.get('passphrase')).toBe('quatre mots parfaitement ordinaires');
        expect(calls[0].body.get('db_name')).toBe('scoutmagic');
        expect(calls[0].body.get('db_password')).toBe('secret');
        expect(calls[0].body.get('_csrf_token')).toBe('setup-tok');
    });

    it('tells the operator to log in with their usual credentials once it succeeds', async () => {
        await readyToRestore();

        global.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ success: true }),
        }));

        document.getElementById('btn-portable-restore').click();
        await settle();

        expect(document.getElementById('portable-restore-result').textContent).toContain('restauré');
        expect(document.getElementById('portable-progress').textContent).toContain('identifiants habituels');
        // Nothing left to fill in: the restored site already has its unit,
        // its accounts and its settings.
        expect(document.getElementById('btn-portable-restore').disabled).toBe(true);
    });

    /**
     * **The big-archive path**, which is the one this feature actually
     * needs: a unit's portable backup is routinely larger than a shared
     * host's `post_max_size`, so the single POST above would never reach
     * the server at all.
     *
     * What is asserted is the hand-off. The shared uploader sends the
     * archive in fragments and returns an identifier; the restore request
     * that follows carries no file, only that identifier — and the same
     * database credentials as the direct path, because the restore keeps
     * them either way (D5).
     */
    it('sends a large archive in fragments and then restores from the upload identifier', async () => {
        await readyToRestore();

        const uploads = [];
        window.ScoutMagicChunkedUpload = {
            CHUNK_THRESHOLD: 1024,
            uploadInChunks: vi.fn((file, url, options) => {
                uploads.push({ name: file.name, url, csrfToken: options.csrfToken });
                options.onProgress(512, 1024);

                return Promise.resolve({ uploadId: 'ab12cd34' });
            }),
        };
        attachFile('portable-file', 'grosse-sauvegarde.zip', 4096);
        document.getElementById('portable-file').dispatchEvent(new Event('change'));

        const calls = [];
        global.fetch = vi.fn((url, init) => {
            calls.push({ url, body: init.body });

            return Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) });
        });

        document.getElementById('btn-portable-restore').click();
        await settle();

        expect(uploads).toHaveLength(1);
        expect(uploads[0].url).toBe('/setup/restore-portable-chunk');
        expect(uploads[0].csrfToken).toBe('setup-tok');

        expect(calls).toHaveLength(1);
        expect(calls[0].url).toBe('/setup/restore-portable');
        expect(calls[0].body.get('upload_id')).toBe('ab12cd34');
        // No file in the body: it went up in fragments, and sending it
        // again is exactly what this path exists to avoid.
        expect(calls[0].body.get('portable_file')).toBeNull();
        expect(calls[0].body.get('db_name')).toBe('scoutmagic');
    });

    /**
     * A failure during the upload is reported as a failure, not as a
     * restore that never answers.
     */
    it('reports an upload that could not finish', async () => {
        await readyToRestore();

        window.ScoutMagicChunkedUpload = {
            CHUNK_THRESHOLD: 1024,
            uploadInChunks: vi.fn(() => Promise.reject(new Error('Connexion interrompue.'))),
        };
        attachFile('portable-file', 'grosse-sauvegarde.zip', 4096);
        document.getElementById('portable-file').dispatchEvent(new Event('change'));

        global.fetch = vi.fn();

        document.getElementById('btn-portable-restore').click();
        await settle();

        expect(global.fetch).not.toHaveBeenCalled();
        expect(document.getElementById('portable-restore-result').textContent).toContain('Connexion interrompue');
        expect(document.getElementById('btn-portable-restore').disabled).toBe(false);
    });

    /**
     * A restore whose schema migration has not converged yet is still a
     * success, and says so differently.
     *
     * `migrated: false` is not a failure — the runner stopped on its time
     * budget and resumes on the next request — but the operator is about
     * to meet the update screen, and meeting it unwarned reads as a
     * restore that went wrong.
     */
    it('warns that the schema is still catching up when the migration has not converged', async () => {
        await readyToRestore();

        global.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ success: true, migrated: false }),
        }));

        document.getElementById('btn-portable-restore').click();
        await settle();

        expect(document.getElementById('portable-restore-result').textContent).toContain('restauré');
        expect(document.getElementById('portable-progress').textContent).toContain('arrière-plan');
        expect(document.getElementById('btn-portable-restore').disabled).toBe(true);
    });

    /**
     * A refusal is reversible: the operator may simply have mistyped the
     * passphrase, and must be able to try again without reloading.
     */
    it('shows the refusal and lets the operator try again', async () => {
        await readyToRestore();

        global.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ success: false, message: 'La phrase de passe ne correspond pas.' }),
        }));

        document.getElementById('btn-portable-restore').click();
        await settle();

        expect(document.getElementById('portable-restore-result').textContent).toContain('phrase de passe');
        expect(document.getElementById('btn-portable-restore').disabled).toBe(false);
    });
});

describe('setup.js: the restore mode (#719)', () => {
    /** The database installed, so only the passphrase is left to gate the restore. */
    async function bootRestoreMode() {
        global.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ success: true, migrated: true, table_count: 40, statements_executed: 40 }),
        }));
        await boot({ installAction: '/setup/install-database', restoreMode: true });
        document.getElementById('btn-test-db').click();
        await settle();
    }

    function typePassphrase(value) {
        const field = /** @type {HTMLInputElement} */ (document.getElementById('deposited-passphrase'));
        field.value = value;
        field.dispatchEvent(new Event('input'));
    }

    it('keeps the restore locked until the passphrase has been checked, even with the database installed', async () => {
        await bootRestoreMode();
        typePassphrase('quatre mots parfaitement ordinaires');

        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-deposited-restore')).disabled).toBe(true);
    });

    it('checks the passphrase first, and says which version the archive really is', async () => {
        await bootRestoreMode();
        typePassphrase('quatre mots parfaitement ordinaires');
        global.fetch = vi.fn(() => jsonResponse({ success: true, version: '1.4.2', installed_version: '1.4.2' }));

        document.getElementById('btn-deposited-check').click();
        await settle();

        const [url, init] = fetch.mock.calls[0];
        expect(url).toBe('/setup/restore-deposited/check');
        expect(init.body.get('passphrase')).toBe('quatre mots parfaitement ordinaires');
        expect(init.body.get('_csrf_token')).toBe('setup-tok');
        expect(document.getElementById('deposited-check-result').textContent).toContain('1.4.2');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-deposited-restore')).disabled).toBe(false);
    });

    it('locks the restore again when the checked passphrase is edited', async () => {
        await bootRestoreMode();
        typePassphrase('quatre mots parfaitement ordinaires');
        global.fetch = vi.fn(() => jsonResponse({ success: true, version: '1.4.2', installed_version: '1.4.2' }));
        document.getElementById('btn-deposited-check').click();
        await settle();

        typePassphrase('quatre mots parfaitement ordinaire');

        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-deposited-restore')).disabled).toBe(true);
    });

    it('shows a wrong passphrase without unlocking anything', async () => {
        await bootRestoreMode();
        typePassphrase('une autre phrase');
        global.fetch = vi.fn(() => jsonResponse({ success: false, message: 'La phrase de passe ne correspond pas à cette archive.' }));

        document.getElementById('btn-deposited-check').click();
        await settle();

        expect(document.getElementById('deposited-check-result').textContent).toContain('phrase de passe');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-deposited-restore')).disabled).toBe(true);
    });

    it('restores the deposited archive with this machine\'s database credentials, without sending a file', async () => {
        await bootRestoreMode();
        typePassphrase('quatre mots parfaitement ordinaires');
        global.fetch = vi.fn(() => jsonResponse({ success: true, version: '1.4.2', installed_version: '1.4.2' }));
        document.getElementById('btn-deposited-check').click();
        await settle();

        global.fetch = vi.fn(() => jsonResponse({ success: true, migrated: true }));
        document.getElementById('btn-deposited-restore').click();
        // One link more than the other chains: a `.catch()` sits before the
        // `.then()` that writes the outcome.
        await settle();
        await settle();

        const [url, init] = fetch.mock.calls[0];
        expect(url).toBe('/setup/restore-portable');
        expect(init.body.get('source')).toBe('deposited');
        expect(init.body.get('db_name')).toBe('scoutmagic');
        expect(init.body.get('passphrase')).toBe('quatre mots parfaitement ordinaires');
        expect(init.body.get('portable_file')).toBeNull();
        expect(document.getElementById('deposited-restore-result').textContent).toContain('Site restauré');
    });

    it('tells the operator when the restore could not delete token.php (#1582)', async () => {
        await bootRestoreMode();
        typePassphrase('quatre mots parfaitement ordinaires');
        global.fetch = vi.fn(() => jsonResponse({ success: true, version: '1.4.2', installed_version: '1.4.2' }));
        document.getElementById('btn-deposited-check').click();
        await settle();

        global.fetch = vi.fn(() => jsonResponse({ success: true, migrated: true, token_deleted: false }));
        document.getElementById('btn-deposited-restore').click();
        await settle();
        await settle();

        expect(document.getElementById('deposited-restore-result').textContent).toContain('Site restauré');
        expect(document.getElementById('deposited-restore-progress').textContent).toContain('token.php');
    });

    it('says nothing about token.php when the restore deleted it', async () => {
        await bootRestoreMode();
        typePassphrase('quatre mots parfaitement ordinaires');
        global.fetch = vi.fn(() => jsonResponse({ success: true, version: '1.4.2', installed_version: '1.4.2' }));
        document.getElementById('btn-deposited-check').click();
        await settle();

        global.fetch = vi.fn(() => jsonResponse({ success: true, migrated: true, token_deleted: true }));
        document.getElementById('btn-deposited-restore').click();
        await settle();
        await settle();

        expect(document.getElementById('deposited-restore-progress').textContent).not.toContain('token.php');
    });

    it('asks the shared confirmation before abandoning, and a refusal sends nothing', async () => {
        await bootRestoreMode();
        global.fetch = vi.fn(() => jsonResponse({ success: true }));
        window.ScoutMagicConfirm.ask = vi.fn(() => Promise.resolve(false));

        document.getElementById('btn-deposited-discard').click();
        await settle();

        expect(window.ScoutMagicConfirm.ask).toHaveBeenCalledTimes(1);
        expect(fetch).not.toHaveBeenCalled();

        window.ScoutMagicConfirm.ask = vi.fn(() => Promise.resolve(true));
        document.getElementById('btn-deposited-discard').click();
        await settle();

        expect(fetch.mock.calls[0][0]).toBe('/setup/restore-deposited/discard');
    });
});

describe('setup.js: the plain-HTTP warning', () => {
    /** jsdom serves the page from http://localhost — exactly the case. */
    it('reveals the warning on a page not loaded over HTTPS', async () => {
        await boot({});

        expect(document.getElementById('setup-insecure-warning').classList.contains('d-none')).toBe(false);
    });
});

describe('setup.js: an already-initialized site', () => {
    /**
     * **No button to click, and no field to read.** Everything the two
     * mail sections own is first-run only: the send mode and the relay
     * (« Courrier sortant › Fournisseurs »), the mail identity and the
     * DKIM key (« Authentification »), the test message (the Sonde) and
     * the DNS panel. The template gates all five behind the same
     * `{% if not is_initialized %}`, so an installed site sees a card of
     * pointers instead, and the only thing left to guarantee is that the
     * script binds NOTHING here and keeps going.
     *
     * This replaces three tests that asserted the opposite — that the
     * « Envoyer un test » button still sent, and that the DKIM button
     * still rebuilt its section, once those fields were gone. All three
     * called `boot({ installed: true })`, the same name the stub misread,
     * so all three actually ran against a first-run page and proved their
     * own neighbours. The page they described — the buttons rendered
     * while the fields they read are absent — is one the template has not
     * been able to produce since issue #545 gated the block that holds
     * them (issue #546).
     */
    it('renders none of the first-run mail controls', async () => {
        await boot({ initialized: true });

        for (const id of [
            'mail_mode', 'smtp-fields', 'smtp_host',
            'mail_from_address', 'mail_from_name', 'dkim_selector', 'dmarc_report_email',
            'dkim-key-section', 'btn-generate-dkim',
            'test_email_recipient', 'btn-test-email', 'email-test-result',
            'btn-check-dns', 'dns-records',
        ]) {
            expect(document.getElementById(id), '#' + id + ' is first-run only').toBeNull();
        }
    });

    /**
     * **The #545 failure mode, pinned from the other side.** This file is
     * one IIFE with no try/catch, so a single null dereference in it
     * aborts every statement below — which is how an installed site ended
     * up unable to save anything at all, from one `addEventListener` on a
     * `mail_mode` that had moved out.
     *
     * What is left on this page is the server card and the database: five
     * connection fields, « Tester », the cron chip and Save. The warning
     * about a database that already has tables is NOT here — it belongs to
     * a first-time install, and `testDatabase()` answers
     * `has_existing_tables: false` outright once the site is initialized
     * (« an already-initialized site's own database is never empty »). So
     * the handler runs with `#db-not-empty-warning` missing, and the four
     * `if (dbNotEmptyWarning)` guards around it are what this asserts.
     */
    it('still tests the database, without the empty-database warning this page has not got', async () => {
        fetch.mockReturnValue(jsonResponse({
            success: true, message: 'Connexion réussie', has_existing_tables: false, table_count: 0,
        }));
        await boot({ initialized: true });

        expect(document.getElementById('db-not-empty-warning')).toBeNull();

        document.getElementById('btn-test-db').click();
        await settle();
        // Twice: a TypeError raised inside the `.then()` does not surface
        // where it was thrown — the handler's own `.catch()` swallows it a
        // microtask LATER and reports « Erreur réseau » over a request that
        // succeeded. Asserting the success text alone passed against a
        // dereference of the missing warning, because the catch had not run
        // yet when the assertion did.
        await settle();

        expect(document.getElementById('db-test-result').textContent).toContain('Connexion réussie');
        expect(document.getElementById('db-test-result').textContent).not.toContain('Erreur');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('btn-save')).disabled).toBe(false);
    });
});

// --- The stub against the page it stands in for ---------------------------
//
// `buildDom()` is a hand-written copy of setup/index.html.twig, and the two
// worst bugs this file has carried were both that copy drifting. #545:
// `mail_mode` emitted unconditionally, so no test could see the
// `addEventListener` on null that left an installed site with a dead Save
// button. #546: the mail identity and the DNS panel gated on a name no
// caller passed, so three tests asserted behaviour on a page that is never
// served, and stayed green for it.
//
// A stub can only be trusted about the page it copies if something checks.
// So the template is read here and compared against the stub, id by id,
// in both directions.

const TEMPLATE_PATH = 'core/View/templates/setup/index.html.twig';
const SCRIPT_PATH = 'public/assets/js/setup.js';
const here = dirname(fileURLToPath(import.meta.url));
const TEMPLATE = readFileSync(resolve(here, '../../', TEMPLATE_PATH), 'utf8');
const SCRIPT = readFileSync(resolve(here, '../../', SCRIPT_PATH), 'utf8');

/**
 * The `{% if %}` conditions still open where `id="…"` is emitted, outermost
 * first — or null when the template has no such id at all. Each entry is
 * the page flag that condition tests, or null for a condition that tests
 * something else (`errors.x is defined`, `has_dkim_key`).
 *
 * The walk keeps a STACK rather than counting, because this template is
 * mostly inline conditions — `class="form-control{% if errors.db_host is
 * defined %} is-invalid{% endif %}"`, a dozen of them before the first
 * gated field. Walking every tag in order lets those open and close on
 * their own; a search backwards for the nearest `{% if %}` would have read
 * one of them instead of the block gate twenty lines above.
 *
 * `{% else %}` flips the branch it belongs to, which this template needs:
 * the SMTP block's else is the card of pointers an installed site gets
 * instead of the fields.
 *
 * @param {string} source
 * @param {string} id
 * @returns {Array<string|null>|null}
 */
function openConditionsAt(source, id) {
    const at = source.indexOf('id="' + id + '"');
    if (at === -1) {
        return null;
    }

    /** @type {Array<string|null>} */
    const open = [];
    const tags = /\{%-?\s*(if|elseif|else|endif)\b([^%]*?)-?%\}/g;
    let tag;
    while ((tag = tags.exec(source)) !== null && tag.index < at) {
        if (tag[1] === 'if') {
            open.push(flagOf(tag[2]));
        } else if (tag[1] === 'endif') {
            open.pop();
        } else if (open.length > 0) {
            open[open.length - 1] = tag[1] === 'else'
                ? invertFlag(open[open.length - 1])
                : flagOf(tag[2]);
        }
    }

    return open;
}

/**
 * Which of the two pages carries `id="…"`.
 *
 * @param {string} source
 * @param {string} id
 * @returns {'first-run'|'installed'|'both'|'absent'|'never'}
 */
function gateFor(source, id) {
    const open = openConditionsAt(source, id);
    if (open === null) {
        return 'absent';
    }

    const firstRun = open.includes('first-run');
    const installed = open.includes('installed');
    if (firstRun && installed) {
        return 'never';
    }

    return firstRun ? 'first-run' : (installed ? 'installed' : 'both');
}

/**
 * The flag a condition tests, or null for one that has nothing to do with
 * it. Deliberately exact: a condition that merely MENTIONS `is_initialized`
 * alongside something else is not a page gate, and reading it as one would
 * answer confidently about a block nobody has checked.
 *
 * @param {string} condition
 * @returns {string|null}
 */
function flagOf(condition) {
    const trimmed = condition.trim();
    if (trimmed === 'not is_initialized') {
        return 'first-run';
    }

    return trimmed === 'is_initialized' ? 'installed' : null;
}

/**
 * @param {string|null} flag
 * @returns {string|null}
 */
function invertFlag(flag) {
    if (flag === 'first-run') {
        return 'installed';
    }

    return flag === 'installed' ? 'first-run' : null;
}

/** Every id the stub actually emits for one set of options. */
function idsRendered(options) {
    buildDom(options);

    return new Set(Array.from(document.querySelectorAll('[id]')).map((node) => node.id));
}

/** Every literal id the template emits, in source order. */
function templateIds() {
    return Array.from(TEMPLATE.matchAll(/id="([^"]+)"/g))
        .map((match) => match[1])
        .filter((id) => !id.includes('{{'));
}

describe('setup.test.js: the stub matches the page it stands in for', () => {
    /**
     * **No exemption list on purpose.** Every id this stub emits is one the
     * template emits too, under the same gate, and the day that stops being
     * true the answer is to fix the stub — not to write the divergence down
     * here, which is how a copy drifts in the first place.
     */
    it('gates every element exactly as the template gates it', () => {
        const firstRun = idsRendered({});
        const installed = idsRendered({ initialized: true });

        /** @type {Record<string, string>} */
        const disagreements = {};
        for (const id of new Set([...firstRun, ...installed])) {
            const stub = firstRun.has(id) && installed.has(id)
                ? 'both'
                : (installed.has(id) ? 'installed' : 'first-run');
            const template = gateFor(TEMPLATE, id);
            if (stub !== template) {
                disagreements[id] = 'the stub renders it on: ' + stub + ' — ' + TEMPLATE_PATH + ' on: ' + template;
            }
        }

        expect(disagreements).toEqual({});
    });

    /**
     * The other direction: a first-run control the SCRIPT reads and the
     * stub does not render is a control no test on this page can reach,
     * which is exactly how #545 stayed invisible until an installed site
     * lost its Save button.
     *
     * Two filters, both narrowing the claim rather than excusing an id:
     * a field the script never names is nothing to this file (`admin_email`,
     * `statistics_enabled` — plain form inputs nobody scripts), and an id
     * that sits under a condition of its own as well as the page gate
     * cannot be demanded of a stub that has to pick one branch
     * (`dkim-pubkey-display`, which the template emits only when a key
     * already exists and the script builds itself otherwise).
     */
    it('renders every first-run-only control the script reads', () => {
        const firstRun = idsRendered({});
        const unreachable = templateIds()
            .filter((id) => gateFor(TEMPLATE, id) === 'first-run')
            .filter((id) => !(openConditionsAt(TEMPLATE, id) || []).includes(null))
            .filter((id) => SCRIPT.includes("'" + id + "'"))
            .filter((id) => !firstRun.has(id));

        expect(unreachable).toEqual([]);
    });

    /**
     * The readers, on a literal fixture whose answer is known in advance.
     *
     * Every id in the real template now agrees with the stub, so a
     * `gateFor()` that answered 'both' to everything — or that read the
     * nearest inline `{% if %}` instead of the block gate — would pass both
     * sweeps above without a murmur. Only a fixture written for the purpose
     * says whether these still read what they claim to.
     */
    it('reads the page gates, and not the inline conditions between them', () => {
        const fixture = `
            <input class="form-control{% if errors.a is defined %} is-invalid{% endif %}" id="always">
            {% if not is_initialized %}
                <input id="first_run_only">
                {% if has_key %}
                    <input id="under_an_unrelated_condition">
                {% else %}
                    <input id="under_that_condition_else">
                {% endif %}
            {% else %}
                <input id="installed_only">
            {% endif %}
            <input id="always_too">
        `;

        expect(gateFor(fixture, 'always')).toBe('both');
        expect(gateFor(fixture, 'first_run_only')).toBe('first-run');
        expect(gateFor(fixture, 'under_an_unrelated_condition')).toBe('first-run');
        expect(gateFor(fixture, 'under_that_condition_else')).toBe('first-run');
        expect(gateFor(fixture, 'installed_only')).toBe('installed');
        // The one that matters most: an `{% endif %}` really does close, so
        // a field after the whole block is not read as gated by it.
        expect(gateFor(fixture, 'always_too')).toBe('both');
        expect(gateFor(fixture, 'never_rendered_anywhere')).toBe('absent');

        // And the second filter of the sweep above can tell the two kinds
        // of nesting apart.
        expect(openConditionsAt(fixture, 'first_run_only')).toEqual(['first-run']);
        expect(openConditionsAt(fixture, 'under_an_unrelated_condition')).toEqual(['first-run', null]);
        expect(openConditionsAt(fixture, 'never_rendered_anywhere')).toBeNull();
    });
});
