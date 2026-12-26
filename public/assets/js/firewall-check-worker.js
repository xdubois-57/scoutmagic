/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Finds the number behind an ALTCHA puzzle (#2108): the N for which
// SHA-256(salt + N) is the challenge, tried from 0 up. Runs in a worker so
// that the page stays responsive; Core\Security\Firewall\ProofOfWork issues
// the puzzle and checks the answer with one hash.
//
// SHA-256 is written out here rather than asked of crypto.subtle for two
// reasons: subtle answers one promise per hash, several times slower on
// inputs this small, and it does not exist outside a secure context, which
// an installation may tolerate (https_required = false).
//
// Protocol: the page posts { salt, challenge, maxnumber }; this worker posts
// { type: 'progress', ratio } now and then, and { type: 'solved', number } or
// { type: 'failed' } once.
(function (root) {
    const K = new Int32Array([
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
        0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
        0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
        0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
        0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
        0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
        0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
        0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
    ]);
    const W = new Int32Array(64);
    const H = new Int32Array(8);

    /**
     * One byte of the padded message, its closing length left out.
     *
     * @param {string} text
     * @param {number} at
     * @returns {number}
     */
    function byteAt(text, at) {
        if (at < text.length) {
            return text.codePointAt(at) & 0xff;
        }

        return at === text.length ? 0x80 : 0;
    }

    /**
     * Fills W for one block. Storing into an Int32Array wraps each sum to
     * 32 bits.
     *
     * @param {string} text
     * @param {number} block
     * @param {boolean} isLast
     */
    function schedule(text, block, isLast) {
        for (let i = 0; i < 16; i++) {
            const at = block * 64 + i * 4;
            W[i] = (byteAt(text, at) << 24) | (byteAt(text, at + 1) << 16)
                | (byteAt(text, at + 2) << 8) | byteAt(text, at + 3);
        }
        if (isLast) {
            W[15] = text.length * 8;
        }
        for (let i = 16; i < 64; i++) {
            const x = W[i - 15];
            const y = W[i - 2];
            const s0 = ((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3);
            const s1 = ((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10);
            W[i] = W[i - 16] + s0 + W[i - 7] + s1;
        }
    }

    /**
     * Mixes the block in W into H. `>>> 0` wraps a sum to 32 bits, which
     * Math.trunc() would not do.
     */
    function compress() {
        let a = H[0], b = H[1], c = H[2], d = H[3], e = H[4], f = H[5], g = H[6], h = H[7];
        for (let i = 0; i < 64; i++) {
            const s1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
            const t1 = h + s1 + ((e & f) ^ (~e & g)) + K[i] + W[i];
            const s0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
            const t2 = s0 + ((a & b) ^ (a & c) ^ (b & c));
            h = g; g = f; f = e; e = (d + t1) >>> 0;
            d = c; c = b; b = a; a = (t1 + t2) >>> 0;
        }
        H[0] += a; H[1] += b; H[2] += c; H[3] += d; H[4] += e; H[5] += f; H[6] += g; H[7] += h;
    }

    /**
     * SHA-256 of an ASCII string, left in H.
     *
     * @param {string} text
     * @returns {Int32Array}
     */
    function digest(text) {
        const blocks = ((text.length + 8) >> 6) + 1;
        H[0] = 0x6a09e667; H[1] = 0xbb67ae85; H[2] = 0x3c6ef372; H[3] = 0xa54ff53a;
        H[4] = 0x510e527f; H[5] = 0x9b05688c; H[6] = 0x1f83d9ab; H[7] = 0x5be0cd19;
        for (let block = 0; block < blocks; block++) {
            schedule(text, block, block === blocks - 1);
            compress();
        }

        return H;
    }

    /**
     * @param {{ salt: string, challenge: string, maxnumber: number }} puzzle
     * @param {(ratio: number) => void} [onProgress]
     * @returns {number|null} the number, or null when none up to maxnumber fits
     */
    function solve(puzzle, onProgress) {
        const target = new Int32Array(8);
        for (let i = 0; i < 8; i++) {
            target[i] = Number.parseInt(puzzle.challenge.slice(i * 8, i * 8 + 8), 16);
        }
        for (let number = 0; number <= puzzle.maxnumber; number++) {
            const hash = digest(puzzle.salt + number);
            if (hash[0] === target[0] && hash.every((word, i) => word === target[i])) {
                return number;
            }
            if (onProgress && number % 5000 === 0) {
                onProgress(number / puzzle.maxnumber);
            }
        }

        return null;
    }

    root.FirewallPuzzle = { digest: digest, solve: solve };

    // Only inside a real worker: the unit tests load this file in a page.
    if (root.WorkerGlobalScope !== undefined && root instanceof root.WorkerGlobalScope) {
        root.addEventListener('message', function (/** @type {MessageEvent} */ event) {
            const number = solve(event.data, function (ratio) {
                root.postMessage({ type: 'progress', ratio: ratio });
            });
            root.postMessage(number === null ? { type: 'failed' } : { type: 'solved', number: number });
        });
    }
})(/** @type {any} */ (globalThis));
