// Shared end-to-end helper: seed an account that has not given its first and
// last name yet, through scripts/e2e-support.php seed-incomplete-profile-account.
//
// That is the state a first sign-in through a confirmed secondary address
// leaves an account in (AuthService::resolveOrCreateAccountForBlindIndex()
// creates it with both names null) and the one the optional dialogs must
// leave alone (issue #1777). No page builds it without a mail round trip, so
// the harness writes the row and hands back the credentials.
import { execFile } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const execFileAsync = promisify(execFile);
const REPO_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');

/**
 * Seeds the account and resolves with its credentials.
 *
 * @param {string} stamp [0-9a-z], at most 16 characters — makes the address
 *        unique, so a scenario replayed against the same instance
 *        (`--repeat-each`) seeds another account rather than colliding
 * @returns {Promise<{ email: string, password: string }>}
 */
export async function seedIncompleteProfileAccount(stamp) {
    const instanceDir = process.env.E2E_INSTANCE_DIR;
    if (!instanceDir) {
        throw new Error(
            'E2E_INSTANCE_DIR is not set. Run the end-to-end tests via `npm run e2e` '
            + '(scripts/e2e.sh), which provisions the instance and exports it.',
        );
    }

    try {
        const { stdout } = await execFileAsync(
            'php',
            [path.join(REPO_ROOT, 'scripts/e2e-support.php'), 'seed-incomplete-profile-account', instanceDir, stamp],
            { timeout: 30_000 },
        );

        return JSON.parse(stdout);
    } catch (error) {
        const details = [error.stdout, error.stderr].filter(Boolean).join('\n').trim();
        throw new Error(`seeding the incomplete-profile account failed:\n${details || error.message}`);
    }
}
