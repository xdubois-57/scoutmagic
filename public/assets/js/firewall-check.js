/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The « Vérification rapide » page (firewall/check.html.twig, #2108): starts
// the proof of work as soon as the page shows, moves the bar, and enables the
// button once the work is done AND the minimum delay of the human check has
// passed — a quick computer would otherwise be refused for being quick.
(function () {
    const root = document.getElementById('firewall-check');
    if (!root) {
        return;
    }
    root.classList.remove('d-none');

    const label = root.querySelector('[data-check-label]');
    const spinner = root.querySelector('[data-check-spinner]');
    const done = root.querySelector('[data-check-done]');
    const progress = /** @type {HTMLProgressElement} */ (root.querySelector('[data-check-progress]'));
    const fill = /** @type {HTMLElement} */ (root.querySelector('[data-check-fill]'));
    const proof = /** @type {HTMLInputElement} */ (root.querySelector('[data-check-proof]'));
    const button = /** @type {HTMLButtonElement} */ (root.querySelector('[data-check-button]'));

    const puzzle = JSON.parse(root.dataset.puzzle);
    // One second more than asked: the server counts whole seconds.
    const waitUntil = Date.now() + (Number(root.dataset.minDelay) + 1) * 1000;

    /** @param {number} ratio between 0 and 1 */
    function show(ratio) {
        const percent = Math.round(Math.min(1, Math.max(0, ratio)) * 100);
        fill.style.width = percent + '%';
        progress.value = percent;
    }

    function fail() {
        spinner.classList.add('d-none');
        label.textContent = 'La vérification n\'a pas pu se terminer. Rechargez la page pour recommencer.';
    }

    /** @param {number} number */
    function finish(number) {
        proof.value = btoa(JSON.stringify({
            algorithm: puzzle.algorithm,
            challenge: puzzle.challenge,
            number: number,
            salt: puzzle.salt,
            signature: puzzle.signature,
        }));
        show(1);
        spinner.classList.add('d-none');
        done.classList.remove('d-none');
        label.textContent = 'Vérification terminée : vous pouvez continuer.';
        button.disabled = false;
    }

    let worker;
    try {
        worker = new Worker(root.dataset.workerUrl);
    } catch {
        fail();
        return;
    }
    worker.addEventListener('error', fail);
    worker.addEventListener('message', function (event) {
        if (event.data.type === 'progress') {
            show(event.data.ratio);
        } else if (event.data.type === 'solved') {
            worker.terminate();
            setTimeout(function () { finish(event.data.number); }, Math.max(0, waitUntil - Date.now()));
        } else {
            worker.terminate();
            fail();
        }
    });
    worker.postMessage({ salt: puzzle.salt, challenge: puzzle.challenge, maxnumber: puzzle.maxnumber });
})();
