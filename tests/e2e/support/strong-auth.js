// Shared end-to-end helpers for the « connexion renforcée » (issue #2261):
// seed the journey's two accounts, and be the authenticator app.
//
// The accounts come from scripts/e2e-support.php seed-strong-auth-accounts,
// one pair per scenario, so that no shared account of the harness ever ends
// up with an app, a choice or a password it did not have before.
//
// The app is RFC 6238 computed here, with node:crypto, from the key the
// assistant shows for manual entry — what a person types into Google or
// Microsoft Authenticator when the QR code will not scan. Nothing is read
// from the server's side: the code the spec types is one the app would
// show, and Core\Security\Totp checks it as it checks any other.
import { createHmac } from 'node:crypto';

import { expect } from '@playwright/test';

import { runSeedCommand } from './support-command.js';

/** Core\Security\Totp: SHA-1, six digits, thirty seconds. */
const PERIOD_SECONDS = 30;
const DIGITS = 6;

/**
 * @typedef {{ email: string, password: string, member_year_id: number, name: string }} SelfAccount
 * @typedef {{ email: string, member_year_id: number, name: string }} ChiefAccount
 */

/**
 * Seeds the two accounts and resolves with what the scenario needs of them.
 *
 * @param {string} stamp [0-9a-z], at most 16 characters
 * @returns {Promise<{ self: SelfAccount, chief: ChiefAccount }>}
 */
export function seedStrongAuthAccounts(stamp) {
    return runSeedCommand('seed-strong-auth-accounts', stamp, 'the connexion renforcée accounts');
}

/**
 * RFC 4648 base32, as Core\Security\Base32 writes it: upper case, no
 * padding, and grouped by four with spaces on the page.
 *
 * @param {string} key
 * @returns {Buffer}
 */
function base32Decode(key) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const clean = key.replace(/[\s=]/g, '').toUpperCase();
    let bits = 0;
    let value = 0;
    /** @type {number[]} */
    const bytes = [];
    for (const character of clean) {
        const index = alphabet.indexOf(character);
        if (index === -1) {
            throw new Error(`Not a base32 key: ${key}`);
        }
        value = (value << 5) | index;
        bits += 5;
        if (bits >= 8) {
            bytes.push((value >>> (bits - 8)) & 0xff);
            bits -= 8;
        }
    }

    return Buffer.from(bytes);
}

/** @returns {number} the period the clock is in now */
export function currentPeriod() {
    return Math.floor(Date.now() / 1000 / PERIOD_SECONDS);
}

/**
 * The code of `period` (RFC 4226 § 5.3, the counter as eight big-endian bytes).
 *
 * @param {string} key the key as the page shows it
 * @param {number} period
 * @returns {string}
 */
export function codeAt(key, period) {
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(period));
    const hash = createHmac('sha1', base32Decode(key)).update(counter).digest();
    const offset = hash[hash.length - 1] & 0x0f;
    const binary = ((hash[offset] & 0x7f) << 24)
        | (hash[offset + 1] << 16)
        | (hash[offset + 2] << 8)
        | hash[offset + 3];

    return String(binary % (10 ** DIGITS)).padStart(DIGITS, '0');
}

/**
 * An authenticator app holding one account: it shows the current code, and
 * remembers the last period it showed one for. The server refuses a period
 * it already accepted (the anti-replay of Core\Security\
 * AuthenticatorAppService), so a second code within the same thirty seconds
 * has to wait for the next period, exactly as a person does.
 */
export class AuthenticatorApp {
    /** @param {string} key */
    constructor(key) {
        this.key = key;
        this.lastPeriod = -1;
    }

    /**
     * The code to type now — after waiting for a period not shown before.
     *
     * Polled rather than slept: the wait ends the moment the clock enters
     * the next period, and is nothing at all when it already has.
     *
     * @returns {Promise<string>}
     */
    async code() {
        const after = this.lastPeriod;
        await expect
            .poll(currentPeriod, { timeout: (PERIOD_SECONDS + 5) * 1000, intervals: [250] })
            .toBeGreaterThan(after);
        this.lastPeriod = currentPeriod();

        return codeAt(this.key, this.lastPeriod);
    }

    /**
     * Six digits no period the server tolerates (one on each side of the
     * current one) could produce.
     *
     * @returns {string}
     */
    wrongCode() {
        const now = currentPeriod();
        const tolerated = new Set([now - 1, now, now + 1, now + 2].map((period) => codeAt(this.key, period)));
        for (let candidate = 0; ; candidate += 1) {
            const code = String((Number(codeAt(this.key, now)) + 1 + candidate) % 1_000_000).padStart(DIGITS, '0');
            if (!tolerated.has(code)) {
                return code;
            }
        }
    }
}
