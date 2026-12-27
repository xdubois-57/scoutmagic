// Playwright configuration for ScoutMagic's end-to-end tests.
//
// Test infrastructure only — the same "development/test tooling, never a
// frontend build step" footing as vitest.config.js (see AGENTS.md § CSS /
// frontend and ARCHITECTURE.md § 15). Production ScoutMagic still ships
// plain, unbundled browser JavaScript and needs neither Node nor a
// browser runtime to run or deploy.
//
// Deliberately narrow for this first iteration:
//   - Chromium only. The goal is a stable boot/release gate, not
//     cross-engine compatibility coverage; adding WebKit/Firefox triples
//     the browser download and the failure surface for no extra signal
//     about "does ScoutMagic boot and render".
//   - Headless, always. There is no graphical session in CI, and a
//     remote/constrained Claude Code environment does not have one either
//     (docs/developpement.md § Tests de bout en bout).
//   - One worker. A single PHP built-in server serves the whole run; it
//     handles one request at a time, so parallel workers would contend
//     for it rather than finish sooner.
//   - No retries anywhere, CI included. A retry budget on a two-assertion
//     boot test hides exactly the flakiness this gate exists to surface.
//
// The server is NOT started by Playwright's own `webServer` option: the
// full lifecycle (throwaway install, database, free port, readiness
// polling, teardown) lives in scripts/e2e.sh so that the release script,
// CI, and a developer all drive the identical one-command path. This
// config expects E2E_BASE_URL to already point at a running instance,
// and fails loudly rather than silently testing something else.
import { defineConfig, devices } from '@playwright/test';

// Scaled ceilings (E2E_TIMEOUT_FACTOR, set by scripts/dast.sh). Moved out
// of this file so specs needing a ceiling of their own use the same
// definition instead of writing a bare number that cannot scale — see
// support/timeouts.js for what that cost.
import { scaled } from './support/timeouts.js';

const baseURL = process.env.E2E_BASE_URL;

// The one directory where a real service worker is allowed to register.
//
// Blocking workers, as `use` below does, is right for every other spec,
// for the reason stated there — a worker fetching and caching in the
// background makes a request log non-deterministic. But blocking it
// everywhere meant
// public/sw.js was never once RUN as a service worker in this repository:
// tests/js/sw.test.js exercises its logic under jsdom, which has no worker
// runtime and says so, and this config blocked the only layer that has
// one. Each half documented itself; neither could name the other, so
// nothing was red (issue #452).
//
// The two projects below partition the suite on this glob — matched by
// one, ignored by the other — so exactly the specs that need a worker get
// one, and the determinism the rest depends on is untouched.
const SERVICE_WORKER_SPECS = '**/service-worker/**/*.spec.js';

if (!baseURL) {
    throw new Error(
        'E2E_BASE_URL is not set. Run the end-to-end tests via `npm run e2e` '
        + '(scripts/e2e.sh), which provisions the application instance and sets it.',
    );
}

/**
 * Chromium launch overrides, assembled from the environment opt-ins
 * (E2E_CHROMIUM_EXECUTABLE, E2E_PROXY_SERVER, E2E_IGNORE_HTTPS_ERRORS).
 * The fake camera (`--use-fake-device-for-media-stream`, and the fake prompt
 * that grants it) is always on: the door screen's scenario opens a real
 * `getUserMedia` stream against the site's real Permissions-Policy (issue
 * #1939), and no scenario depends on a camera being absent — those that
 * need a refusal stub `getUserMedia` themselves.
 *
 * @returns {{launchOptions?: import('@playwright/test').LaunchOptions, proxy?: {server: string}}}
 */
function launchArguments() {
    /** @type {import('@playwright/test').LaunchOptions} */
    const launchOptions = {};
    /** @type {{launchOptions?: import('@playwright/test').LaunchOptions, proxy?: {server: string}}} */
    const use = {};

    if (process.env.E2E_CHROMIUM_EXECUTABLE) {
        launchOptions.executablePath = process.env.E2E_CHROMIUM_EXECUTABLE;
    }

    /** @type {string[]} */
    const args = ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'];

    if (process.env.E2E_PROXY_SERVER) {
        use.proxy = { server: process.env.E2E_PROXY_SERVER };
        args.push('--proxy-bypass-list=<-loopback>');
    }

    // The same opt-in as `ignoreHTTPSErrors` below, enforced one layer
    // lower. It widens nothing: the run that sets E2E_IGNORE_HTTPS_ERRORS
    // (scripts/dast.sh) already ignores every certificate error, and the
    // switch only changes WHEN the error is ignored.
    //
    // `ignoreHTTPSErrors` alone ignores it after the fact. The handshake
    // with ZAP's certificate, which nothing trusts, still fails; the
    // failure is handed to a request, and Chromium restarts that request
    // with the certificate allowed — for that request only. The socket
    // pool gives a connection being opened to the highest-priority request
    // waiting, so a navigation started while the previous page's assets
    // are still loading (each opening its connections without that
    // allowance) collects their failures, one restart each. Chromium caps
    // restarts at 32 per request (kMaxRestarts,
    // net/http/http_network_transaction.cc) and then fails the navigation
    // with net::ERR_TOO_MANY_RETRIES: a click or a goto() that leaves the
    // page on chrome-error://. That was the DAST job's
    // cookie-consent-accept.spec.js:83 failure and its
    // rental-lifecycle.spec.js one (giveRenterAddress()), never a
    // security finding. A local net-log through ZAP measured navigations
    // restarted up to 24 times; with this switch the handshake succeeds
    // and no request restarts at all.
    if (process.env.E2E_IGNORE_HTTPS_ERRORS === '1') {
        args.push('--ignore-certificate-errors');
    }

    launchOptions.args = args;

    if (Object.keys(launchOptions).length > 0) {
        use.launchOptions = launchOptions;
    }

    return use;
}

export default defineConfig({
    testDir: './specs',
    outputDir: './test-results',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    // A generous but finite ceiling: a cold first request pays for Twig
    // template compilation and the module registry scan, and CI runners
    // are slower than a laptop. Nothing here should ever wait this long.
    timeout: scaled(60_000),
    expect: { timeout: scaled(10_000) },
    // Fails the run if a test is left focused with .only, which would
    // silently reduce a release gate to a subset of itself.
    forbidOnly: !!process.env.CI,
    // 'list' for whoever is watching the run (a developer's terminal, the
    // CI log, scripts/release.sh's gate output), plus an HTML report that
    // CI uploads as an artifact when the job fails.
    // The third one names the red scenarios as annotations and in the job
    // summary on GitHub Actions, where an agent reading the API can see
    // them (issue #912); it does nothing anywhere else.
    //
    // The fourth is the evidence run's alone: CI splits the suite over
    // several jobs (issue #2096), and a `blob` report is what each part
    // leaves for scripts/e2e-merge-parts.sh to make ONE HTML report of. CI
    // names the file (PLAYWRIGHT_BLOB_OUTPUT_FILE), so no two parts can
    // carry the same name.
    reporter: [
        ['list'],
        ['html', { outputFolder: './playwright-report', open: 'never' }],
        ['../../scripts/e2e-summary-reporter.mjs'],
        ...(process.env.PLAYWRIGHT_BLOB_OUTPUT_FILE ? [/** @type {['blob']} */ (['blob'])] : []),
    ],
    use: {
        baseURL,
        // Diagnostics on failure only — a green run leaves nothing behind
        // to upload or clean up. One exception: E2E_EVIDENCE=1 (set by the
        // release workflow's evidence run, .github/workflows/checks.yml)
        // keeps a screenshot per test, so the Playwright report in the
        // evidence pack shows what each scenario actually rendered. Traces
        // and videos stay retain-on-failure in both modes — they are what
        // makes a pack enormous, and a video of a test that behaved is not
        // evidence anybody watches.
        trace: 'retain-on-failure',
        screenshot: process.env.E2E_EVIDENCE === '1' ? 'on' : 'only-on-failure',
        video: 'retain-on-failure',
        // The service worker (public/sw.js) would keep fetching and
        // caching pages in the background for the whole run, making both
        // the request log this test asserts on and the server's load
        // non-deterministic. It is not part of "does the application boot
        // and render".
        //
        // The default, therefore, and not the only setting: the
        // `service-worker` project below turns it back on for the specs
        // under specs/service-worker/, which are about the worker itself
        // (SERVICE_WORKER_SPECS above, issue #452).
        serviceWorkers: 'block',
        // Bootstrap's overlay races, closed at the source rather than
        // waited around one dialog at a time.
        //
        // Modal.hide() is a no-op while the opening transition runs (the
        // trap support/confirm-dialog.js and support/section-editor.js
        // each document from their own corner). `toBeVisible()` passes the
        // instant `.show` lands, which is the START of the fade — so a
        // spec that opens a dialog and acts on it promptly can call hide()
        // inside that window. The dialog then stays open forever AND
        // leaves its backdrop, which swallows every later click, so the
        // NEXT overlay in the same spec "never opens" either. That is one
        // bug wearing two faces, and it is why the failures never repeat
        // on the same spec.
        //
        // It bit the DAST job (scripts/dast.sh) about one run in five
        // while `npm run e2e` stayed green on the identical commit: same
        // specs, same code, just enough extra latency through OWASP ZAP
        // and the TLS terminator to change which side of the race won.
        // Five consecutive CI failures, five different specs, every one an
        // overlay stuck in its pre-click state at exactly the 40 s ceiling
        // — and not one of them a security finding.
        //
        // 'reduce' zeroes the transition durations Bootstrap actually
        // measures. Verified in a browser rather than read off the
        // stylesheet: modal 0.15s, .modal-dialog 0.3s, .offcanvas 0.3s and
        // .modal-backdrop 0.15s all compute to 0s under it, and a probe
        // that opens a modal and clicks its close button as fast as it can
        // goes from 25 stuck runs out of 25 to 0 out of 25.
        //
        // Nothing is lost by testing this way. The one spec that asserts
        // on an animation (the reaction picker unfolding, in
        // groups-discussion.spec.js) asks for 'no-preference' itself,
        // and the two places the site reads this setting
        // (groups.js's reaction card, nav-rail.js's rail) only swap a
        // smooth scroll for an instant one — "the same landing place,
        // without the travel", as groups.js puts it. Real users who set
        // the preference get this behaviour, so it is a supported path,
        // not a test-only mode.
        reducedMotion: 'reduce',
        actionTimeout: scaled(10_000),
        navigationTimeout: scaled(30_000),
        // The security scan (scripts/dast.sh) serves the throwaway
        // instance over a certificate generated for that one run and
        // trusted by nothing — see scripts/dast-support.php's
        // generate-cert. Unset, which is every other caller including
        // `npm run e2e`, this stays false and a certificate problem is
        // still a test failure. launchArguments() pairs it with
        // --ignore-certificate-errors, for the reason written there.
        ignoreHTTPSErrors: process.env.E2E_IGNORE_HTTPS_ERRORS === '1',
    },
    projects: [
        {
            name: 'chromium',
            // Everything but the worker's own specs. Paired with the
            // `testMatch` below: a spec belongs to exactly one project,
            // never both and never neither.
            testIgnore: SERVICE_WORKER_SPECS,
            use: {
                ...devices['Desktop Chrome'],
                // Escape hatch for environments where Playwright's own
                // browser download is unavailable but a compatible
                // Chromium already exists on disk (e.g. a remote or
                // sandboxed Claude Code container shipping one under
                // /opt/pw-browsers). Unset — the normal case, CI and
                // developer machines alike — Playwright resolves its own
                // managed browser exactly as before.
                //
                // E2E_PROXY_SERVER routes the whole run through a proxy —
                // OWASP ZAP, when scripts/dast.sh is driving. Same
                // opt-in shape and same reasoning: unset, behaviour is
                // strictly unchanged and `npm run e2e` never sees a
                // proxy.
                //
                // --proxy-bypass-list=<-loopback> is NOT optional when
                // the proxy is set. Chromium bypasses any proxy for
                // loopback addresses by default, and this application is
                // served on localhost: without it ZAP records nothing,
                // every scenario still passes, and the scan reports a
                // clean site it never saw. scripts/dast-support.php's
                // assert-sitemap exists to catch that, but the argument
                // is what prevents it.
                ...launchArguments(),
            },
        },
        {
            // The worker's own lifecycle: install, activate, a shell
            // served out of a real Cache Storage, a navigation made with
            // the network down. None of that can be observed with workers
            // blocked, and none of it can be observed under jsdom either
            // — this project is the only place in the repository where
            // public/sw.js runs as what it is (issue #452).
            //
            // It stays a project rather than a per-test override because
            // `serviceWorkers` is a context option: Playwright reads it
            // when the browser context is created, so a test cannot turn
            // it on for itself.
            name: 'service-worker',
            testMatch: SERVICE_WORKER_SPECS,
            use: {
                ...devices['Desktop Chrome'],
                ...launchArguments(),
                serviceWorkers: 'allow',
            },
        },
    ],
});
