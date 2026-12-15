// Isolated JavaScript unit test — jsdom only, fetch mocked, exercising the
// REAL public/assets/js/outbound-mail-routing-test.js (imported below, never
// reimplemented here). The file is an IIFE that reads the DOM at import
// time, so each test builds its fixture first and then imports the module
// via vi.resetModules() + await import().
//
// What matters: the address goes in a POST body and nowhere else, the
// answer is laid out lane by lane, and every string the server sends back —
// the domain typed included — reaches the page as text, never as HTML.
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** core/View/templates/config/outbound_mail/_routing_test.html.twig, reduced to what the script reads. */
const PAGE = `
    <form id="routing-test-form" method="post" action="/config/courrier-sortant/acheminement/tester"
          data-url="/config/courrier-sortant/acheminement/tester" novalidate>
        <input type="text" id="routing-test-address" name="address">
        <button type="submit" id="routing-test-submit" disabled>Tester</button>
    </form>
    <output id="routing-test-output" class="d-block" aria-live="polite"></output>`;

const DIAGNOSIS = {
    success: true,
    domain: 'hotmail.be',
    family: 'Microsoft',
    origin: 'domaine public connu',
    lanes: [
        {
            key: 'authentication', label: 'Authentification',
            rule: 'Exception manuelle : famille Microsoft', order: ['Mailjet', 'Brevo'], note: null,
        },
        {
            key: 'transactional', label: 'Transactionnel',
            rule: 'Exception manuelle : famille Microsoft', order: ['Brevo'],
            note: 'Mailjet indisponible (quota du jour épuisé) : ordre habituel.',
        },
        {
            key: 'bulk', label: 'Masse',
            rule: 'Aucune exception', order: [], note: 'Aucun relais disponible maintenant dans cette voie.',
        },
    ],
};

function jsonResponse(data, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(data) });
}

describe('outbound-mail-routing-test.js', () => {
    beforeEach(() => {
        vi.resetModules();
        document.head.innerHTML = '<meta name="csrf-token" content="tok-123">';
        document.body.innerHTML = PAGE;
        global.fetch = vi.fn(() => jsonResponse(DIAGNOSIS));
    });

    async function boot() {
        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/outbound-mail-routing-test.js');
    }

    const el = (id) => document.getElementById(id);

    function submit(value) {
        el('routing-test-address').value = value;
        el('routing-test-form').dispatchEvent(new Event('submit', { cancelable: true }));
    }

    it('does nothing on a page without the card', async () => {
        document.body.innerHTML = '<p>Une autre page</p>';
        await expect(boot()).resolves.not.toThrow();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('enables the button only once the script runs', async () => {
        expect(el('routing-test-submit').disabled).toBe(true);
        await boot();
        expect(el('routing-test-submit').disabled).toBe(false);
    });

    it('refuses an empty input without asking the server', async () => {
        await boot();
        submit('   ');

        expect(fetch).not.toHaveBeenCalled();
        expect(el('routing-test-output').textContent).toBe('Saisissez une adresse e-mail ou un domaine.');
    });

    it('posts the address in a JSON body with the CSRF token, never in the URL', async () => {
        await boot();
        submit(' prenom@hotmail.be ');

        await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
        const [url, options] = fetch.mock.calls[0];
        expect(url).toBe('/config/courrier-sortant/acheminement/tester');
        expect(url).not.toContain('hotmail');
        expect(options.method).toBe('POST');
        expect(JSON.parse(options.body)).toEqual({ address: 'prenom@hotmail.be', _csrf_token: 'tok-123' });
    });

    it('lays the diagnosis out lane by lane', async () => {
        await boot();
        submit('prenom@hotmail.be');

        await vi.waitFor(() => expect(el('routing-test-output').textContent).toContain('Authentification'));
        const output = el('routing-test-output');
        expect(output.querySelector('code').textContent).toBe('hotmail.be');
        expect(output.textContent).toContain('famille Microsoft (domaine public connu).');
        expect(output.textContent).toContain('1. Mailjet → 2. Brevo');
        expect(output.textContent).toContain('Mailjet indisponible (quota du jour épuisé) : ordre habituel.');
        expect(output.textContent).toContain('Aucun relais disponible maintenant dans cette voie.');
        expect(output.textContent).toContain(
            'Un relais qui accepte le message ne garantit pas qu’il arrive en boîte de réception.'
        );
        expect(output.querySelectorAll('.col')).toHaveLength(3);
        // A lane with nothing usable has no order line at all.
        expect(output.querySelectorAll('.col')[2].textContent).not.toContain('Ordre prévu maintenant');
    });

    it('says how the domain is known when it has no family', async () => {
        global.fetch = vi.fn(() => jsonResponse({
            ...DIAGNOSIS, domain: 'fai-exemple.be', family: null, origin: 'fournisseur non reconnu',
        }));
        await boot();
        submit('fai-exemple.be');

        await vi.waitFor(() => expect(el('routing-test-output').textContent).toContain('fournisseur non reconnu.'));
        expect(el('routing-test-output').querySelector('p').textContent)
            .toBe('Domaine fai-exemple.be — fournisseur non reconnu.');
    });

    it('writes what the server sends as text, never as markup', async () => {
        global.fetch = vi.fn(() => jsonResponse({
            ...DIAGNOSIS, domain: '<img src=x onerror=alert(1)>', family: '<b>Microsoft</b>',
        }));
        await boot();
        submit('prenom@hotmail.be');

        await vi.waitFor(() => expect(el('routing-test-output').textContent).toContain('<img'));
        expect(el('routing-test-output').querySelector('img')).toBeNull();
        expect(el('routing-test-output').querySelector('b')).toBeNull();
    });

    it('shows the server’s own refusal', async () => {
        global.fetch = vi.fn(() => jsonResponse(
            { success: false, error: 'Saisissez une adresse e-mail ou un domaine.' },
            422
        ));
        await boot();
        submit('localhost');

        await vi.waitFor(() => expect(el('routing-test-output').querySelector('.alert-danger')).not.toBeNull());
        expect(el('routing-test-output').textContent).toBe('Saisissez une adresse e-mail ou un domaine.');
    });

    it('says the test failed when the answer is not JSON', async () => {
        global.fetch = vi.fn(() => Promise.resolve({
            ok: false, status: 500, json: () => Promise.reject(new Error('HTML')),
        }));
        await boot();
        submit('prenom@hotmail.be');

        await vi.waitFor(() => expect(el('routing-test-output').textContent).toContain('n’a pas pu aboutir'));
        await vi.waitFor(() => expect(el('routing-test-submit').disabled).toBe(false));
    });
});
