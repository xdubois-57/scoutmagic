// Isolated JavaScript unit test of public/assets/js/firewall-check-worker.js
// (#2108): the SHA-256 written there against Node's, and the search for the
// number. The worker's own listener stays off outside a WorkerGlobalScope.
import { createHash } from 'node:crypto';
import { describe, expect, it, vi } from 'vitest';
import '../../public/assets/js/firewall-check-worker.js';

const { digest, solve } = globalThis.FirewallPuzzle;
const sha256 = (text) => createHash('sha256').update(text, 'latin1').digest('hex');
const hex = (words) => Array.from(words, (word) => (word >>> 0).toString(16).padStart(8, '0')).join('');

describe('firewall-check-worker.js', () => {
    it('computes the SHA-256 of any length around the block limits', () => {
        for (let length = 0; length < 200; length++) {
            const text = 'aZ9?=&'.repeat(34).slice(0, length);
            expect(hex(digest(text))).toBe(sha256(text));
        }
    });

    it('finds the number, the first and the last included', () => {
        const salt = '0123456789abcdef01234567?expires=1800000000&';
        for (const number of [0, 1, 4321, 6000]) {
            expect(solve({ salt, challenge: sha256(salt + number), maxnumber: 6000 })).toBe(number);
        }
    });

    it('gives up past the maximum, having told how far it went', () => {
        const onProgress = vi.fn();
        const salt = 'salt&';
        expect(solve({ salt, challenge: sha256(salt + 10001), maxnumber: 10000 }, onProgress)).toBeNull();
        expect(onProgress.mock.calls.map(([ratio]) => ratio)).toEqual([0, 0.5, 1]);
    });
});
