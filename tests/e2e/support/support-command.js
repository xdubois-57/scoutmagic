// Shared end-to-end helper: run one `scripts/e2e-support.php <command>
// <instance-dir> <stamp>` seed command and parse the JSON it prints.
//
// The seeds (an account with no names, a ticketed event, …) all travel the
// same way — the harness writes rows no page can build without a detour, and
// hands back what the scenario needs — so the process plumbing lives here once
// and each seed helper is only its name and its result type.
import { execFile } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const execFileAsync = promisify(execFile);
const REPO_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');

/**
 * @param {string} command the e2e-support.php command (`seed-…`)
 * @param {string} stamp [0-9a-z], at most 16 characters
 * @param {string} what what is being seeded, for the error message
 * @returns {Promise<any>} the JSON the command printed
 */
export async function runSeedCommand(command, stamp, what) {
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
            [path.join(REPO_ROOT, 'scripts/e2e-support.php'), command, instanceDir, stamp],
            { timeout: 30_000 },
        );

        return JSON.parse(stdout);
    } catch (error) {
        const details = [error.stdout, error.stderr].filter(Boolean).join('\n').trim();
        throw new Error(`seeding ${what} failed:\n${details || error.message}`);
    }
}
