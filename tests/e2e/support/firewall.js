// Shared end-to-end helpers for the application firewall (#2108).
import { execFile } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const execFileAsync = promisify(execFile);
const REPO_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');

/**
 * A visitor of their own: no cookie, and an address of the documentation
 * ranges, which scripts/e2e-client-address.php hands to the application.
 * The run's own address, 127.0.0.1, is never examined by the firewall.
 *
 * @param {import('@playwright/test').Browser} browser
 * @param {string} address
 */
export async function visitorFrom(browser, address) {
    const context = await browser.newContext({
        baseURL: process.env.E2E_BASE_URL,
        ignoreHTTPSErrors: process.env.E2E_IGNORE_HTTPS_ERRORS === '1',
        serviceWorkers: 'block',
        extraHTTPHeaders: { 'X-E2E-Client-Address': address },
    });

    return { context, page: await context.newPage() };
}

/**
 * Two addresses only a scanner asks for: one offence.
 *
 * @param {import('@playwright/test').BrowserContext} context
 */
export async function probe(context) {
    await context.request.get('/wp-login.php');
    await context.request.get('/.env');
}

/** Lets the ten minutes pass after which new probes are a repeat offence. */
export async function letTenMinutesPass() {
    await execFileAsync(
        'php',
        [path.join(REPO_ROOT, 'scripts/e2e-support.php'), 'firewall-later'],
        { timeout: 30_000 },
    );
}
