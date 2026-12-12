// Shared end-to-end helper: seed an account that has not given its first and
// last name yet, through scripts/e2e-support.php seed-incomplete-profile-account.
//
// That is the state a first sign-in through a confirmed secondary address
// leaves an account in (AuthService::resolveOrCreateAccountForBlindIndex()
// creates it with both names null) and the one the optional dialogs must
// leave alone (issue #1777). No page builds it without a mail round trip, so
// the harness writes the row and hands back the credentials.
import { runSeedCommand } from './support-command.js';

/**
 * Seeds the account and resolves with its credentials.
 *
 * @param {string} stamp [0-9a-z], at most 16 characters — makes the address
 *        unique, so a scenario replayed against the same instance
 *        (`--repeat-each`) seeds another account rather than colliding
 * @returns {Promise<{ email: string, password: string }>}
 */
export function seedIncompleteProfileAccount(stamp) {
    return runSeedCommand('seed-incomplete-profile-account', stamp, 'the incomplete-profile account');
}
