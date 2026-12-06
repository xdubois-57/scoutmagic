// Isolated JavaScript unit test — jsdom only. No PHP server, no MySQL, no
// real network and no real Service Worker runtime: fetch, Response and the
// Cache Storage API are all mocked below. Exercises the REAL implementation
// in public/sw.js (imported below, never reimplemented here) through the
// `globalThis.ScoutMagicServiceWorkerInternals` hook that file exposes for
// exactly this purpose — see the comment at the bottom of sw.js.
//
// sw.js is a classic service-worker script, so importing it here evaluates
// its top-level code and registers its install/activate/fetch/message/push
// handlers against jsdom's window. That is harmless: nothing in this spec
// dispatches those events, and no top-level statement touches caches.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '../../public/sw.js';

const sw = globalThis.ScoutMagicServiceWorkerInternals;

// jsdom DEFINES `self`, and retryOnce() reads `self.navigator?.onLine`.
// A cleanup that DELETED the binding made that read throw ReferenceError
// in every later test instead of retrying — the catch then served the
// offline page, so those tests passed without ever exercising the retry.
// Restore what was there.
const realSelf = global.self;

// Minimal Cache Storage fake. Keyed by cache name; each cache stores
// Request-or-string -> Response. Enough for open/match/put/keys/delete,
// plus the one option the app-shell branch depends on: `ignoreSearch`,
// which the real Cache Storage uses to resolve `/assets/js/api.js?v=X`
// onto the bare `/assets/js/api.js` entry the precache wrote.
function createCachesFake(seed = {}) {
    const stores = new Map(Object.entries(seed).map(([k, v]) => [k, new Map(Object.entries(v))]));
    const keyOf = (req) => (typeof req === 'string' ? req : req.url);
    const withoutQuery = (key) => key.split('?')[0];

    function cacheFor(name) {
        if (!stores.has(name)) stores.set(name, new Map());
        const store = stores.get(name);
        return {
            match: vi.fn((req) => Promise.resolve(store.get(keyOf(req)))),
            put: vi.fn((req, res) => { store.set(keyOf(req), res); return Promise.resolve(); }),
            addAll: vi.fn(() => Promise.resolve()),
            keys: vi.fn(() => Promise.resolve([...store.keys()])),
        };
    }

    return {
        stores,
        open: vi.fn((name) => Promise.resolve(cacheFor(name))),
        match: vi.fn((req, options = {}) => {
            for (const store of stores.values()) {
                const hit = store.get(keyOf(req));
                if (hit) return Promise.resolve(hit);
            }
            if (options.ignoreSearch) {
                const bare = withoutQuery(keyOf(req));
                for (const store of stores.values()) {
                    for (const [key, hit] of store) {
                        if (withoutQuery(key) === bare) return Promise.resolve(hit);
                    }
                }
            }
            return Promise.resolve(undefined);
        }),
        keys: vi.fn(() => Promise.resolve([...stores.keys()])),
        delete: vi.fn((name) => Promise.resolve(stores.delete(name))),
    };
}

// jsdom has no Response. Only the surface sw.js actually touches.
function makeResponse(body, { ok = true, redirected = false, status = 200, statusText = 'OK', headers = {} } = {}) {
    const h = new Map(Object.entries(headers).map(([k, v]) => [k.toLowerCase(), v]));
    return {
        ok, redirected, status, statusText,
        headers: { get: (n) => (h.has(n.toLowerCase()) ? h.get(n.toLowerCase()) : null) },
        text: () => Promise.resolve(body),
        clone() { return makeResponse(body, { ok, redirected, status, statusText, headers }); },
    };
}

beforeEach(() => {
    vi.restoreAllMocks();
    global.Response = class { constructor(body, init = {}) { Object.assign(this, { body, ...init }); } };
});

// ---------------------------------------------------------------------------
// isWhitelisted — the rule that has three implementations
// ---------------------------------------------------------------------------
describe('sw.js: isListed() — the exact list, never a pattern (#883)', () => {
    const LIST = { pages: ['/', '/contact', '/members/12', '/news', '/news/41'], last: ['/aide', '/aide/installer-application'] };
    const at = (path) => new URL(path, self.location.origin);

    it('lists nothing when no list has been received yet', () => {
        expect(sw.isListed(at('/contact'), null)).toBe(false);
    });

    it('holds exactly the addresses of the list, help included', () => {
        expect(sw.isListed(at('/contact'), LIST)).toBe(true);
        expect(sw.isListed(at('/members/12'), LIST)).toBe(true);
        expect(sw.isListed(at('/aide/installer-application'), LIST)).toBe(true);
    });

    // What the patterns let through: any member's fiche, any article.
    it('never holds another member\'s fiche, an older article, or a management page', () => {
        expect(sw.isListed(at('/members/13'), LIST)).toBe(false);
        expect(sw.isListed(at('/news/7'), LIST)).toBe(false);
        expect(sw.isListed(at('/news/manage'), LIST)).toBe(false);
        expect(sw.isListed(at('/contacts'), LIST)).toBe(false);
    });

    it('never holds an address with a query string: /news?page=2 is not /news', () => {
        expect(sw.isListed(at('/news?page=2'), LIST)).toBe(false);
    });

    // The referrer of an image may be another site embedding it: its
    // /contact is not ours.
    it('never holds another origin', () => {
        expect(sw.isListed(new URL('https://elsewhere.example/contact'), LIST)).toBe(false);
    });
});

// ---------------------------------------------------------------------------
// formatOfflineTimestamp
// ---------------------------------------------------------------------------
describe('sw.js: formatOfflineTimestamp()', () => {
    it('falls back to a generic label with no Date header', () => {
        expect(sw.formatOfflineTimestamp(null)).toBe('Version hors ligne');
        expect(sw.formatOfflineTimestamp(undefined)).toBe('Version hors ligne');
        expect(sw.formatOfflineTimestamp('')).toBe('Version hors ligne');
    });

    it('renders the French month name and zero-padded minutes', () => {
        // Construct via Date so the assertion is timezone-independent.
        const d = new Date(2026, 2, 7, 9, 5);
        expect(sw.formatOfflineTimestamp(d.toISOString()))
            .toBe('Version hors ligne du 7 mars, 9 h 05');
    });

    it('does not pad the hour', () => {
        const d = new Date(2026, 11, 25, 18, 42);
        expect(sw.formatOfflineTimestamp(d.toISOString()))
            .toBe('Version hors ligne du 25 décembre, 18 h 42');
    });
});

// ---------------------------------------------------------------------------
// injectOfflineBanner
// ---------------------------------------------------------------------------
describe('sw.js: injectOfflineBanner()', () => {
    it('injects the banner immediately after <body>, preserving its attributes', async () => {
        const res = await sw.injectOfflineBanner(
            makeResponse('<html><body class="x" data-y="1"><p>hi</p></body></html>'), null);

        expect(res.body).toContain('<body class="x" data-y="1"><div class="alert alert-warning');
        expect(res.body).toContain('Version hors ligne');
        expect(res.body).toContain('<p>hi</p>');
    });

    it('injects only once even when the markup mentions body again', async () => {
        const res = await sw.injectOfflineBanner(makeResponse('<body></body><body></body>'), null);
        expect(res.body.match(/alert-warning/g)).toHaveLength(1);
    });

    it('leaves markup untouched when there is no <body> tag to anchor to', async () => {
        const res = await sw.injectOfflineBanner(makeResponse('<p>fragment</p>'), null);
        expect(res.body).toBe('<p>fragment</p>');
    });

    it('carries the cached response status and headers through', async () => {
        const src = makeResponse('<body></body>', { status: 203, statusText: 'Cached' });
        const res = await sw.injectOfflineBanner(src, null);
        expect(res.status).toBe(203);
        expect(res.statusText).toBe('Cached');
        expect(res.headers).toBe(src.headers);
    });

    it('renders the cached copy age from the Date header', async () => {
        const d = new Date(2026, 2, 7, 9, 5);
        const res = await sw.injectOfflineBanner(makeResponse('<body></body>'), d.toISOString());
        expect(res.body).toContain('Version hors ligne du 7 mars, 9 h 05');
    });
});

// ---------------------------------------------------------------------------
// networkFirstWithCacheFallback — the caching decision
// ---------------------------------------------------------------------------
describe('sw.js: networkFirstWithCacheFallback()', () => {
    const url = new URL('https://example.test/members/12');
    const request = { url: url.href, mode: 'navigate' };
    const config = { account_scope: 'acct1', version: '1.2.3', staleness_days: 7, standalone: true };
    const cacheName = 'content-acct1-1.2.3';

    it('returns the live response and caches it when online and standalone', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>live</body>')));

        const res = await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        expect(await res.text()).toBe('<body>live</body>');
        await vi.waitFor(() => expect(caches.stores.get(cacheName)?.size).toBe(1));
    });

    /**
     * The fast path settles respondWith() the instant the live response is
     * returned, so its cache write needs the event held open exactly as
     * the slow path's refresh does — otherwise the page is never cached
     * and the next offline visit finds nothing.
     */
    it('holds the event open for the cache write on the fast path too', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>live</body>')));
        const event = { waitUntil: vi.fn() };

        await sw.networkFirstWithCacheFallback(request, url, config, undefined, event, true);

        expect(event.waitUntil).toHaveBeenCalledTimes(1);
        await vi.waitFor(() => expect(caches.stores.get(cacheName)?.size).toBe(1));
    });

    it('does NOT write to cache from a plain browser tab (standalone false)', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>live</body>')));

        await sw.networkFirstWithCacheFallback(request, url, { ...config, standalone: false }, undefined, undefined, true);

        expect(caches.stores.get(cacheName)?.size ?? 0).toBe(0);
    });

    it('never caches a redirected response (a bounce to /login)', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>login</body>', { redirected: true })));

        await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        expect(caches.stores.get(cacheName)?.size ?? 0).toBe(0);
    });

    it('never caches a non-ok response', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('nope', { ok: false, status: 500 })));

        await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        expect(caches.stores.get(cacheName)?.size ?? 0).toBe(0);
    });

    it('serves a fresh cached copy with the offline banner when the network fails', async () => {
        const cached = makeResponse('<body>cached</body>', { headers: { date: new Date().toUTCString() } });
        global.caches = createCachesFake({ [cacheName]: { [request.url]: cached } });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const res = await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        expect(res.body).toContain('cached</body>');
        expect(res.body).toContain('alert-warning');
    });

    it('falls back to /offline when the network fails and nothing is cached', async () => {
        const offline = makeResponse('<body>offline page</body>');
        global.caches = createCachesFake({ 'app-shell': { '/offline': offline } });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const res = await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        expect(res).toBe(offline);
    });

    it('discards a cached copy older than staleness_days in favour of /offline', async () => {
        const old = new Date(Date.now() - 8 * 24 * 60 * 60 * 1000).toUTCString();
        const offline = makeResponse('<body>offline page</body>');
        global.caches = createCachesFake({
            [cacheName]: { [request.url]: makeResponse('<body>stale</body>', { headers: { date: old } }) },
            'app-shell': { '/offline': offline },
        });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const res = await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        expect(res).toBe(offline);
    });

    it('keeps a cached copy that is just inside the staleness window', async () => {
        const recent = new Date(Date.now() - 6 * 24 * 60 * 60 * 1000).toUTCString();
        global.caches = createCachesFake({
            [cacheName]: { [request.url]: makeResponse('<body>ok</body>', { headers: { date: recent } }) },
        });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const res = await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        expect(res.body).toContain('ok</body>');
    });

    it('treats a cached copy with no Date header as infinitely stale', async () => {
        const offline = makeResponse('<body>offline page</body>');
        global.caches = createCachesFake({
            [cacheName]: { [request.url]: makeResponse('<body>undated</body>') },
            'app-shell': { '/offline': offline },
        });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        expect(await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true)).toBe(offline);
    });

    // NaN is not > anything, so a bare `ageMs > threshold` would call an
    // unparseable date fresh and serve a copy of entirely unknown age.
    it('treats a cached copy with an unparseable Date header as stale', async () => {
        const offline = makeResponse('<body>offline page</body>');
        global.caches = createCachesFake({
            [cacheName]: { [request.url]: makeResponse('<body>bad date</body>', { headers: { date: 'not a date' } }) },
            'app-shell': { '/offline': offline },
        });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        expect(await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true)).toBe(offline);
    });

    // A negative age is not > the threshold either. A clock that jumped
    // backwards (or a server dating into the future) must not make an
    // arbitrarily old copy look current.
    it('treats a future-dated cached copy as stale', async () => {
        const ahead = new Date(Date.now() + 3 * 24 * 60 * 60 * 1000).toUTCString();
        const offline = makeResponse('<body>offline page</body>');
        global.caches = createCachesFake({
            [cacheName]: { [request.url]: makeResponse('<body>ahead</body>', { headers: { date: ahead } }) },
            'app-shell': { '/offline': offline },
        });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        expect(await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true)).toBe(offline);
    });

    // The setting's own default (30, ARCHITECTURE.md) — the same figure
    // offline-nav.js uses to show a link as available offline.
    it('defaults to a 30-day window when staleness_days is absent', async () => {
        const old = new Date(Date.now() - 31 * 24 * 60 * 60 * 1000).toUTCString();
        const offline = makeResponse('<body>offline page</body>');
        global.caches = createCachesFake({
            [cacheName]: { [request.url]: makeResponse('<body>stale</body>', { headers: { date: old } }) },
            'app-shell': { '/offline': offline },
        });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const res = await sw.networkFirstWithCacheFallback(
            request, url, { ...config, staleness_days: undefined }, undefined, undefined, true);

        expect(res).toBe(offline);
    });

    it('scopes the cache name by account and version', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>x</body>')));

        await sw.networkFirstWithCacheFallback(request, url, { ...config, account_scope: 'other', version: '9' }, undefined, undefined, true);

        expect(caches.open).toHaveBeenCalledWith('content-other-9');
    });

    // ── the scope the response was actually served under (issue #252) ──

    /**
     * The worker answers a navigation from the config the PREVIOUS page
     * delivered. After a silent expiry and a reconnection as somebody
     * else, the first navigation therefore holds the OLD scope — and
     * writing then puts this reader's page into the other's cache.
     */
    it('does not cache when the response was served under another account scope', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(
            makeResponse('<body>live</body>', { headers: { 'X-Offline-Scope': 'acct2' } })
        ));

        await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);
        await vi.waitFor(() => expect(caches.stores.get(cacheName)?.size ?? 0).toBe(0));
    });

    it('drops the stale scope\'s caches rather than merely declining to write', async () => {
        const caches = createCachesFake({
            'content-acct1-1.2.3': { [request.url]: makeResponse('<body>acct1</body>') },
            'content-acct2-1.2.3': { [request.url]: makeResponse('<body>acct2</body>') },
        });
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(
            makeResponse('<body>live</body>', { headers: { 'X-Offline-Scope': 'acct2' } })
        ));

        await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        await vi.waitFor(() => expect(caches.stores.has('content-acct1-1.2.3')).toBe(false));
        expect(caches.stores.has('content-acct2-1.2.3')).toBe(true);
    });

    it('caches normally when the served scope agrees with the stored one', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(
            makeResponse('<body>live</body>', { headers: { 'X-Offline-Scope': 'acct1' } })
        ));

        await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        await vi.waitFor(() => expect(caches.stores.get(cacheName)?.size).toBe(1));
    });

    /**
     * A response with no header says nothing — an older build still in
     * flight, or a response the worker cannot read headers off. It must
     * behave exactly as it did before this guard existed.
     */
    it('treats a response without the header as agreeing', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>live</body>')));

        await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        await vi.waitFor(() => expect(caches.stores.get(cacheName)?.size).toBe(1));
    });
});

// ---------------------------------------------------------------------------
// purgeContentCachesExcept — what a change of identity leaves behind
// ---------------------------------------------------------------------------
describe('sw.js: purgeContentCachesExcept()', () => {
    it('drops every content cache but the scope named', async () => {
        const caches = createCachesFake({
            'content-a-1': {}, 'content-a-2': {}, 'content-b-1': {}, 'app-shell-1': {},
        });
        global.caches = caches;

        await sw.purgeContentCachesExcept('b');

        expect([...caches.stores.keys()]).toEqual(['content-b-1', 'app-shell-1']);
    });

    /**
     * A scope's own caches include every VERSION of it — the version
     * suffix is the app's, not the account's, and an older one left
     * behind is the same account's data.
     */
    it('keeps every version of the scope named', async () => {
        const caches = createCachesFake({ 'content-a-1': {}, 'content-a-2': {}, 'content-b-1': {} });
        global.caches = caches;

        await sw.purgeContentCachesExcept('a');

        expect([...caches.stores.keys()].sort()).toEqual(['content-a-1', 'content-a-2']);
    });

    /**
     * A scope that is a PREFIX of another must not take that other's
     * caches with it — 'content-1-' never matches 'content-12-'.
     */
    it('does not confuse one scope with another that starts the same way', async () => {
        const caches = createCachesFake({ 'content-1-9': {}, 'content-12-9': {} });
        global.caches = caches;

        await sw.purgeContentCachesExcept('1');

        expect([...caches.stores.keys()]).toEqual(['content-1-9']);
    });

    it('keeps nothing when no scope is named — the plain logout purge', async () => {
        const caches = createCachesFake({ 'content-a-1': {}, 'content-b-1': {}, 'app-shell-1': {} });
        global.caches = caches;

        await sw.purgeAllContentCaches();

        expect([...caches.stores.keys()]).toEqual(['app-shell-1']);
    });
});

// ---------------------------------------------------------------------------
// handleNavigate — routing into the branches above
// ---------------------------------------------------------------------------
describe('sw.js: handleNavigate()', () => {
    const url = new URL('https://example.test/members/12');
    const request = { url: url.href, mode: 'navigate' };

    // Cleanup that a failing expectation cannot skip. Deleting the stub on
    // the last line of a test means a single real failure leaves
    // `self.navigator.onLine === false` set for everything after it —
    // retryOnce() then refuses to fetch in unrelated tests, and one failure
    // becomes a cascade that buries its own cause.
    afterEach(() => {
        global.self = realSelf;
    });

    function seedConfig(config, list = null) {
        const stored = config === null ? {} : {
            'offline-config': {
                'https://offline-config.internal/v1': { json: () => Promise.resolve(config) },
                ...(list ? { 'https://offline-config.internal/list': { json: () => Promise.resolve(list) } } : {}),
            },
        };
        global.caches = createCachesFake({ ...stored, 'app-shell': { '/offline': makeResponse('<body>offline</body>') } });
    }

    it('bypasses the cache entirely when no config has been delivered', async () => {
        seedConfig(null);
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>live</body>')));

        await sw.handleNavigate(request, url);

        expect(fetch).toHaveBeenCalledWith(request);
        expect(caches.open).not.toHaveBeenCalledWith(expect.stringContaining('content-'));
    });

    it('bypasses the cache when consent is absent', async () => {
        seedConfig({ consent: false, account_scope: 'a', version: '1' }, { scope: 'a', pages: ['/members/12'], last: [] });
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>live</body>')));

        await sw.handleNavigate(request, url);

        expect(caches.open).not.toHaveBeenCalledWith(expect.stringContaining('content-'));
    });

    it('serves /offline rather than a network error for a page with no copy', async () => {
        seedConfig({ consent: true, account_scope: 'a', version: '1' }, { scope: 'a', pages: ['/contact'], last: [] });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const res = await sw.handleNavigate(request, url);

        expect(res.body ?? await res.text()).toContain('offline');
    });

    /**
     * Cache Storage can be denied or evicted outright, and getOfflineConfig()
     * rejects when it is. Letting that through would reject respondWith()
     * and land the installed app on the browser's own network-error
     * interstitial — the one thing the precached page exists to replace.
     */
    it('still answers when the offline configuration cannot be read at all', async () => {
        const offline = makeResponse('<body>offline</body>');
        global.caches = {
            open: vi.fn(() => Promise.reject(new Error('storage denied'))),
            match: vi.fn(() => Promise.resolve(offline)),
        };
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        global.self = { navigator: { onLine: false } };

        const res = await sw.handleNavigate(request, url, undefined);

        expect(res).toBe(offline);
    });

    it('writes a page of the list into the content cache', async () => {
        const url = new URL('/members/12', self.location.origin);
        const request = { url: url.href, mode: 'navigate' };
        seedConfig(
            { consent: true, account_scope: 'a', version: '1', standalone: true },
            { scope: 'a', pages: ['/members/12'], last: [] }
        );
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>member</body>')));

        await sw.handleNavigate(request, url);

        await vi.waitFor(() => expect(caches.stores.get('content-a-1')?.has(url.href)).toBe(true));
    });

    // #883: the fiche of a member not linked to this account, visited
    // online in the installed app, is never cached.
    it('never writes a page off the list, visited or not', async () => {
        const url = new URL('/members/12', self.location.origin);
        const request = { url: url.href, mode: 'navigate' };
        seedConfig(
            { consent: true, account_scope: 'a', version: '1', standalone: true },
            { scope: 'a', pages: ['/members/7'], last: [] }
        );
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>someone else</body>')));

        const res = await sw.handleNavigate(request, url);
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(res.body ?? await res.text()).toContain('someone else');
        expect(caches.stores.get('content-a-1')?.has(url.href) ?? false).toBe(false);
    });

    it('never writes under a list received for another account', async () => {
        const url = new URL('/members/12', self.location.origin);
        const request = { url: url.href, mode: 'navigate' };
        seedConfig(
            { consent: true, account_scope: 'a', version: '1', standalone: true },
            { scope: 'b', pages: ['/members/12'], last: [] }
        );
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>member</body>')));

        await sw.handleNavigate(request, url);
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(caches.stores.get('content-a-1')?.has(url.href) ?? false).toBe(false);
    });

    // Offline, a page is available if and only if it really is in the
    // cache — whatever put it there (a copy from before the list changed
    // is pruned by the next pass, not refused here).
    it('serves the copy a page has, offline, whether or not it is on the list', async () => {
        seedConfig({ consent: true, account_scope: 'a', version: '1', standalone: true, staleness_days: 30 }, null);
        caches.stores.set('content-a-1', new Map([[url.href, makeResponse('<body>kept</body>', { headers: { date: new Date().toUTCString() } })]]));
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        global.self = { navigator: { onLine: false } };

        const res = await sw.handleNavigate(request, url, undefined);

        expect(res.body ?? await res.text()).toContain('kept');
    });
});

// ---------------------------------------------------------------------------
// startNetworkRequest — the navigation's fetch starts before the config read
// ---------------------------------------------------------------------------
describe('sw.js: startNetworkRequest()', () => {
    const request = { url: 'https://example.test/calendar', mode: 'navigate' };

    it('uses the response the browser preloaded and never fetches again', async () => {
        const preloaded = makeResponse('<body>preloaded</body>');
        global.fetch = vi.fn();

        const res = await sw.startNetworkRequest(request, Promise.resolve(preloaded));

        expect(res).toBe(preloaded);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('falls back to fetch() when preload resolves to nothing (unsupported, or not used)', async () => {
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>fetched</body>')));

        const res = await sw.startNetworkRequest(request, Promise.resolve(undefined));

        expect(await res.text()).toBe('<body>fetched</body>');
        expect(fetch).toHaveBeenCalledWith(request);
    });

    // A preload that resolves to nothing sends this into fetch(). When THAT
    // fetch fails, the failure belongs to retryOnce() — firing a second
    // identical request here first only spends another round trip on the
    // connection that just failed.
    it('does not fire a second fetch when the fallback one fails', async () => {
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        await expect(sw.startNetworkRequest(request, Promise.resolve(undefined))).rejects.toThrow('offline');
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    // The case the guard exists for stays intact: the PRELOAD itself failed,
    // nothing was fetched, so fetch() is the first attempt and not a second.
    it('still falls back to fetch() when the preload promise rejects', async () => {
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>fetched</body>')));

        const res = await sw.startNetworkRequest(request, Promise.reject(new Error('preload failed')));

        expect(await res.text()).toBe('<body>fetched</body>');
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('fetches when there is no preload promise at all', async () => {
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>fetched</body>')));

        await sw.startNetworkRequest(request, undefined);

        expect(fetch).toHaveBeenCalledWith(request);
    });

    it('is started before the offline configuration has been read, so the read costs the navigation nothing', async () => {
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>live</body>')));
        let releaseConfig;
        const configRead = new Promise((resolve) => { releaseConfig = resolve; });
        global.caches = { open: vi.fn(() => configRead), match: vi.fn(() => Promise.resolve(undefined)) };
        const url = new URL(request.url);

        const navigation = sw.handleNavigate(request, url, undefined);
        await Promise.resolve();
        await Promise.resolve();
        expect(fetch).toHaveBeenCalledWith(request);

        releaseConfig({ match: () => Promise.resolve(undefined) });
        expect(await (await navigation).text()).toBe('<body>live</body>');
    });

    // The reported bug, at its source: a rejected preload is NOT proof of
    // being offline. The browser made that request before this worker was
    // even awake, and it fails for reasons that are not connectivity.
    it('retries with a plain fetch() when the browser preload rejects', async () => {
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>fetched</body>')));

        const res = await sw.startNetworkRequest(request, Promise.reject(new Error('preload cancelled')));

        expect(await res.text()).toBe('<body>fetched</body>');
        expect(fetch).toHaveBeenCalledWith(request);
    });

    it('does not double-fetch when there was no preload to fail', async () => {
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        await expect(sw.startNetworkRequest(request, undefined)).rejects.toThrow();

        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('hands a preloaded response through handleNavigate on the whitelisted path too', async () => {
        const url = new URL('https://example.test/members/12');
        const req = { url: url.href, mode: 'navigate' };
        global.caches = createCachesFake({
            'offline-config': { 'https://offline-config.internal/v1': { json: () => Promise.resolve({ consent: true, whitelist: [{ path: '/members/', match: 'child' }], account_scope: 'a', version: '1', standalone: true }) } },
        });
        global.fetch = vi.fn();
        const preloaded = makeResponse('<body>member</body>');

        const res = await sw.handleNavigate(req, url, Promise.resolve(preloaded));

        expect(res).toBe(preloaded);
        expect(fetch).not.toHaveBeenCalled();
    });
});

// ---------------------------------------------------------------------------
// retryOnce — one more attempt before the app calls itself offline
// ---------------------------------------------------------------------------
describe('sw.js: retryOnce()', () => {
    const request = { url: 'https://example.test/groups/3', mode: 'navigate' };

    afterEach(() => {
        global.self = realSelf;
    });

    it('tries the request again when the browser still believes it is online', async () => {
        global.self = { navigator: { onLine: true } };
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('<body>second try</body>')));

        const res = await sw.retryOnce(request);

        expect(await res.text()).toBe('<body>second try</body>');
    });

    // navigator.onLine is a reliable NO: flight mode must reach the
    // offline page immediately, not after a doomed extra round trip.
    it('does not retry at all when the device is known to be offline', async () => {
        global.self = { navigator: { onLine: false } };
        global.fetch = vi.fn();

        await expect(sw.retryOnce(request)).rejects.toThrow();

        expect(fetch).not.toHaveBeenCalled();
    });
});

// ---------------------------------------------------------------------------
// A failed navigation gets that second attempt before /offline is shown
// ---------------------------------------------------------------------------
describe('sw.js: handleNavigate() retries before showing the offline page', () => {
    const url = new URL('https://example.test/groups/3');
    const request = { url: url.href, mode: 'navigate' };

    afterEach(() => {
        global.self = realSelf;
    });

    it('serves the page a retry succeeds in fetching, not "Pas de connexion"', async () => {
        global.self = { navigator: { onLine: true } };
        global.caches = createCachesFake({ 'app-shell': { '/offline': makeResponse('<body>offline</body>') } });
        let attempt = 0;
        global.fetch = vi.fn(() => {
            attempt++;
            return attempt === 1
                ? Promise.reject(new Error('resumed from frozen'))
                : Promise.resolve(makeResponse('<body>live</body>'));
        });

        const res = await sw.handleNavigate(request, url, undefined);

        expect(await res.text()).toBe('<body>live</body>');
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    // The regression the restore above guards: this test deliberately does
    // NOT stub `self`, so it runs against jsdom's own. A cleanup that
    // deleted the binding made `self.navigator?.onLine` throw here, the
    // catch served the offline page, and the retry was never exercised —
    // a test that passed while covering nothing.
    it('retries against the ambient self, with no stub of its own', async () => {
        global.caches = createCachesFake({ 'app-shell': { '/offline': makeResponse('<body>offline</body>') } });
        let attempt = 0;
        global.fetch = vi.fn(() => {
            attempt++;
            return attempt === 1
                ? Promise.reject(new Error('resumed from frozen'))
                : Promise.resolve(makeResponse('<body>live</body>'));
        });

        const res = await sw.handleNavigate(request, url, undefined);

        expect(await res.text()).toBe('<body>live</body>');
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('still shows the offline page when the retry fails too', async () => {
        global.self = { navigator: { onLine: true } };
        const offline = makeResponse('<body>offline</body>');
        global.caches = createCachesFake({ 'app-shell': { '/offline': offline } });
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const res = await sw.handleNavigate(request, url, undefined);

        expect(res).toBe(offline);
    });
});

// ---------------------------------------------------------------------------
// offlinePage — respondWith(undefined) is a TypeError, so never undefined
// ---------------------------------------------------------------------------
describe('sw.js: offlinePage()', () => {
    it('returns the precached page when it is there', async () => {
        const offline = makeResponse('<body>offline</body>');
        global.caches = createCachesFake({ 'app-shell': { '/offline': offline } });

        expect(await sw.offlinePage()).toBe(offline);
    });

    // A shell cache purged out from under this call must not turn into
    // the browser's own network-error interstitial — the very thing the
    // precached page exists to replace in an installed app.
    it('builds a minimal French page when the shell cache has nothing', async () => {
        global.caches = createCachesFake();

        const res = await sw.offlinePage();

        expect(res).toBeTruthy();
        expect(res.body).toContain('Pas de connexion');
    });

    // #883: the screen says WHY a page is not there — the maintainer hunted
    // for a long time before finding functional cookies switched off.
    it('says why a page is missing, with the number of days the page sent', async () => {
        global.caches = createCachesFake({
            'offline-config': {
                'https://offline-config.internal/v1': { json: () => Promise.resolve({ staleness_days: 30 }) },
            },
        });

        const res = await sw.offlinePage();

        expect(res.body).toContain('cookies fonctionnels sont activés');
        expect(res.body).toContain('il y a moins de 30 jours');
    });

    it('says « récemment » rather than a figure it does not know', async () => {
        global.caches = createCachesFake();

        const res = await sw.offlinePage();

        expect(res.body).toContain('ouverte avec une connexion récemment');
        expect(res.body).not.toContain('moins de');
    });

    it('counts one day in the singular, and refuses a nonsense figure', () => {
        expect(sw.offlineConditions(1)).toContain('il y a moins de 1 jour.');
        expect(sw.offlineConditions(0)).toContain('récemment');
        expect(sw.offlineConditions('abc')).toContain('récemment');
    });
});

// ---------------------------------------------------------------------------
// Cache Storage itself can be unavailable — private browsing, site data
// blocked, a quota error. Every read below feeds respondWith(), so a
// rejection that escapes lands the installed app on the browser's own
// network-error interstitial. A cache that cannot be read holds nothing.
// ---------------------------------------------------------------------------
describe('sw.js: a Cache Storage that rejects instead of missing', () => {
    const url = new URL('https://example.test/members/12');
    const request = { url: url.href, mode: 'navigate' };
    const config = { account_scope: 'acct1', version: '1.2.3', staleness_days: 7, standalone: true };

    it('still builds the offline page when caches.match() rejects', async () => {
        global.caches = { match: vi.fn(() => Promise.reject(new Error('SecurityError'))) };

        const res = await sw.offlinePage();

        expect(res.body).toContain('Pas de connexion');
    });

    it('answers the navigation when caches.open() rejects', async () => {
        const offline = makeResponse('<body>offline page</body>');
        global.caches = {
            open: vi.fn(() => Promise.reject(new Error('QuotaExceededError'))),
            match: vi.fn(() => Promise.resolve(offline)),
        };
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        expect(await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true)).toBe(offline);
    });

    it('answers the navigation when cache.match() rejects', async () => {
        const offline = makeResponse('<body>offline page</body>');
        global.caches = {
            open: vi.fn(() => Promise.resolve({
                match: vi.fn(() => Promise.reject(new Error('SecurityError'))),
                put: vi.fn(() => Promise.resolve()),
            })),
            match: vi.fn(() => Promise.resolve(offline)),
        };
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        expect(await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true)).toBe(offline);
    });

    // The banner injection reads the cached body, and that read can fail
    // too. It is part of reading the cache, so it must land on the offline
    // page rather than escape into respondWith().
    it('treats a cached copy whose body cannot be read as no copy at all', async () => {
        const offline = makeResponse('<body>offline page</body>');
        const unreadable = makeResponse('<body>cached</body>', { headers: { date: new Date().toUTCString() } });
        unreadable.text = () => Promise.reject(new Error('storage read failed'));
        global.caches = {
            open: vi.fn(() => Promise.resolve({
                match: vi.fn(() => Promise.resolve(unreadable)),
                put: vi.fn(() => Promise.resolve()),
            })),
            match: vi.fn(() => Promise.resolve(offline)),
        };
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        expect(await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true)).toBe(offline);
    });

    // Both reads broken at once: the last resort is the generated page,
    // and it must still be a real Response — respondWith(undefined) is a
    // TypeError, which is the interstitial all over again.
    it('never resolves to undefined when nothing at all can be read', async () => {
        global.caches = {
            open: vi.fn(() => Promise.reject(new Error('SecurityError'))),
            match: vi.fn(() => Promise.reject(new Error('SecurityError'))),
        };
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const res = await sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);

        expect(res).toBeTruthy();
        expect(res.body).toContain('Pas de connexion');
    });
});

// ---------------------------------------------------------------------------
// The slow network: a cached copy beats a blank screen
// ---------------------------------------------------------------------------
describe('sw.js: networkFirstWithCacheFallback() on a slow network', () => {
    const url = new URL('https://example.test/members/12');
    const request = { url: url.href, mode: 'navigate' };
    const config = { account_scope: 'acct1', version: '1.2.3', staleness_days: 7, standalone: true };
    const cacheName = 'content-acct1-1.2.3';

    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('serves the cached copy, labelled as such, rather than waiting out a hanging request', async () => {
        const cached = makeResponse('<body>cached</body>', { headers: { date: new Date().toUTCString() } });
        global.caches = createCachesFake({ [cacheName]: { [request.url]: cached } });
        // Never settles: the reader would otherwise stare at a blank
        // screen for as long as the connection stays bad.
        global.fetch = vi.fn(() => new Promise(() => {}));

        const navigation = sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);
        await vi.advanceTimersByTimeAsync(sw.NETWORK_TIMEOUT_MS + 10);
        const res = await navigation;

        expect(res.body).toContain('cached</body>');
        // And it says which of the two things happened: the device is not
        // offline, the network is slow, and the live request is still on.
        expect(res.body).toContain('Réseau lent');
    });

    /**
     * The reader stops waiting; the refresh must not. respondWith()
     * settling ends the fetch event, and a worker whose event is done may
     * be terminated at once — which would abort the live request and lose
     * the cache.put() it was about to make.
     */
    it('holds the fetch event open for the refresh it no longer answers with', async () => {
        const cached = makeResponse('<body>cached</body>', { headers: { date: new Date().toUTCString() } });
        global.caches = createCachesFake({ [cacheName]: { [request.url]: cached } });
        global.fetch = vi.fn(() => new Promise(() => {}));
        const event = { waitUntil: vi.fn() };

        const navigation = sw.networkFirstWithCacheFallback(request, url, config, undefined, event, true);
        await vi.advanceTimersByTimeAsync(sw.NETWORK_TIMEOUT_MS + 10);
        await navigation;

        expect(event.waitUntil).toHaveBeenCalledTimes(1);
        expect(event.waitUntil.mock.calls[0][0]).toBeInstanceOf(Promise);
    });

    it('does not fail the navigation when the event can no longer be extended', async () => {
        const cached = makeResponse('<body>cached</body>', { headers: { date: new Date().toUTCString() } });
        global.caches = createCachesFake({ [cacheName]: { [request.url]: cached } });
        global.fetch = vi.fn(() => new Promise(() => {}));
        // What a real worker throws once the event is already settled.
        const event = { waitUntil: vi.fn(() => { throw new Error('InvalidStateError'); }) };

        const navigation = sw.networkFirstWithCacheFallback(request, url, config, undefined, event, true);
        await vi.advanceTimersByTimeAsync(sw.NETWORK_TIMEOUT_MS + 10);

        expect((await navigation).body).toContain('cached</body>');
    });

    it('keeps waiting when there is nothing cached to show instead', async () => {
        global.caches = createCachesFake({ 'app-shell': { '/offline': makeResponse('<body>offline</body>') } });
        let release;
        global.fetch = vi.fn(() => new Promise((resolve) => { release = resolve; }));

        const navigation = sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);
        await vi.advanceTimersByTimeAsync(sw.NETWORK_TIMEOUT_MS + 10);
        release(makeResponse('<body>late but live</body>'));

        expect(await (await navigation).text()).toBe('<body>late but live</body>');
    });

    it('lets a merely slow-but-answering network win the race', async () => {
        const cached = makeResponse('<body>cached</body>', { headers: { date: new Date().toUTCString() } });
        global.caches = createCachesFake({ [cacheName]: { [request.url]: cached } });
        global.fetch = vi.fn(() => new Promise((resolve) => {
            setTimeout(() => resolve(makeResponse('<body>live</body>')), sw.NETWORK_TIMEOUT_MS - 1000);
        }));

        const navigation = sw.networkFirstWithCacheFallback(request, url, config, undefined, undefined, true);
        await vi.advanceTimersByTimeAsync(sw.NETWORK_TIMEOUT_MS + 10);

        expect(await (await navigation).text()).toBe('<body>live</body>');
    });
});

// ---------------------------------------------------------------------------
// App-shell freshness — the two rules the `?v=` cache-buster cannot enforce
// on its own. Reproduces the production bug: an install put a new page in
// front of the previous /assets/js/api.js, and Configuration > Maintenance
// died on « window.ScoutMagicApi.pollSlot is not a function ».
// ---------------------------------------------------------------------------
describe('sw.js: precacheRequests()', () => {
    beforeEach(() => {
        global.Request = class {
            constructor(url, init = {}) {
                this.url = url;
                this.cache = init.cache;
            }
        };
    });

    it('fetches every precached URL past the browser HTTP cache', () => {
        const requests = sw.precacheRequests();

        expect(requests).toHaveLength(sw.APP_SHELL_URLS.length);
        expect(requests.every((request) => request.cache === 'reload')).toBe(true);
    });

    it('precaches api.js — the file whose stale copy broke the maintenance page', () => {
        const urls = sw.precacheRequests().map((request) => request.url);

        expect(urls).toContain('/assets/js/api.js');
    });

    it('keeps each URL as its own cache key, query string included', () => {
        const urls = sw.precacheRequests().map((request) => request.url);

        expect(urls).toEqual(sw.APP_SHELL_URLS);
        expect(urls.some((url) => url.includes('?v='))).toBe(true);
    });
});

describe('sw.js: isSupersededShellRequest()', () => {
    it('accepts a request carrying no version at all (/offline, /favicon.ico)', () => {
        expect(sw.isSupersededShellRequest(new URL('https://example.test/offline'))).toBe(false);
    });

    it('accepts the version this worker itself precached', () => {
        expect(sw.isSupersededShellRequest(
            new URL('https://example.test/assets/js/api.js?v=' + sw.VERSION)
        )).toBe(false);
    });

    it('rejects any other version — the page is from a build this worker never saw', () => {
        expect(sw.isSupersededShellRequest(
            new URL('https://example.test/assets/js/api.js?v=1.0.42-abcdef1234')
        )).toBe(true);
    });
});

describe('sw.js: appShellResponse()', () => {
    const cachedApi = () => makeResponse('window.ScoutMagicApi = { postJson: 1 };');
    const liveApi = () => makeResponse('window.ScoutMagicApi = { postJson: 1, pollSlot: 1 };');

    function shellCache(entry = cachedApi()) {
        return createCachesFake({
            'app-shell-dev-icons-1': { 'https://example.test/assets/js/api.js': entry },
        });
    }

    function requestFor(query) {
        const url = new URL('https://example.test/assets/js/api.js' + query);
        return { request: { url: url.href }, url };
    }

    it('serves the precached copy, ignoreSearch, for its own version', async () => {
        global.caches = shellCache();
        global.fetch = vi.fn();
        const { request, url } = requestFor('?v=' + sw.VERSION);

        const res = await sw.appShellResponse(request, url);

        expect(await res.text()).toContain('postJson: 1 }');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('falls through to the network when nothing is precached', async () => {
        global.caches = createCachesFake();
        global.fetch = vi.fn(() => Promise.resolve(liveApi()));
        const { request, url } = requestFor('');

        expect(await (await sw.appShellResponse(request, url)).text()).toContain('pollSlot');
    });

    it('goes to the network for a version it never precached, rather than serve the old script', async () => {
        global.caches = shellCache();
        global.fetch = vi.fn(() => Promise.resolve(liveApi()));
        const { request, url } = requestFor('?v=1.0.42-abcdef1234');

        const res = await sw.appShellResponse(request, url);

        expect(await res.text()).toContain('pollSlot');
        expect(fetch).toHaveBeenCalledWith(request);
    });

    it('still answers offline from the cache when that network attempt fails', async () => {
        global.caches = shellCache();
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        const { request, url } = requestFor('?v=1.0.42-abcdef1234');

        expect(await (await sw.appShellResponse(request, url)).text()).toContain('postJson: 1 }');
    });

    it('prefers the cached copy over a 404 from a half-written deploy', async () => {
        global.caches = shellCache();
        global.fetch = vi.fn(() => Promise.resolve(makeResponse('nope', { ok: false, status: 404 })));
        const { request, url } = requestFor('?v=1.0.42-abcdef1234');

        expect(await (await sw.appShellResponse(request, url)).text()).toContain('postJson: 1 }');
    });

    it('returns the network failure when the cache holds nothing either', async () => {
        global.caches = createCachesFake();
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        const { request, url } = requestFor('?v=1.0.42-abcdef1234');

        await expect(sw.appShellResponse(request, url)).rejects.toThrow('offline');
    });
});

// ---------------------------------------------------------------------------
// The push handler and its two named steps
// ---------------------------------------------------------------------------
// The offline configuration as the page last stored it, holding the push
// recipient tag of the account signed in (issue #1123). `undefined` stores
// no configuration at all.
function storedRecipient(tag, expiresAt = Date.now() + 86400000) {
    const config = tag === undefined
        ? undefined
        : { account_scope: '7', push_recipient_tag: tag, push_recipient_expires_at: expiresAt };
    return createCachesFake(config === undefined ? {} : {
        'offline-config': { 'https://offline-config.internal/v1': { json: () => Promise.resolve(config) } },
    });
}

describe('sw.js: orElse() and nudgeOpenTabs()', () => {
    afterEach(() => {
        delete global.self.clients;
        delete global.self.registration;
        delete global.navigator.setAppBadge;
        delete global.caches;
    });

    it('orElse() turns a rejection into the fallback and leaves a resolution alone', async () => {
        await expect(sw.orElse(Promise.reject(new Error('x')), 'fallback')).resolves.toBe('fallback');
        await expect(sw.orElse(Promise.resolve('kept'), 'fallback')).resolves.toBe('kept');
    });

    it('nudgeOpenTabs() tells every open window how many are unread', async () => {
        const clientA = { postMessage: vi.fn() };
        const clientB = { postMessage: vi.fn() };
        const matchAll = vi.fn(() => Promise.resolve([clientA, clientB]));
        global.self.clients = { matchAll };

        await sw.nudgeOpenTabs(4);

        expect(matchAll).toHaveBeenCalledWith({ type: 'window', includeUncontrolled: true });
        expect(clientA.postMessage).toHaveBeenCalledWith({ type: 'push-received', unreadCount: 4 });
        expect(clientB.postMessage).toHaveBeenCalledWith({ type: 'push-received', unreadCount: 4 });
    });

    it('a push shows the notification, sets the badge, and nudges the open tabs', async () => {
        const client = { postMessage: vi.fn() };
        const showNotification = vi.fn(() => Promise.resolve());
        global.self.registration = { showNotification };
        global.self.clients = { matchAll: vi.fn(() => Promise.resolve([client])) };
        global.navigator.setAppBadge = vi.fn(() => Promise.reject(new Error('no badge here')));
        global.caches = storedRecipient('tag-of-the-account');

        const waits = [];
        const event = new Event('push');
        event.data = { json: () => ({
            title: 'Salut', body: 'Corps', url: '/x', unread_count: 3, recipient: 'tag-of-the-account',
        }) };
        event.waitUntil = (promise) => waits.push(promise);
        global.self.dispatchEvent(event);
        await Promise.all(waits);

        expect(showNotification).toHaveBeenCalledWith('Salut', { body: 'Corps', data: { url: '/x' } });
        expect(global.navigator.setAppBadge).toHaveBeenCalledWith(3);
        expect(client.postMessage).toHaveBeenCalledWith({ type: 'push-received', unreadCount: 3 });
    });
});

// ---------------------------------------------------------------------------
// Issue #1274: a notification opens only a path of this site
// ---------------------------------------------------------------------------
describe('sw.js: a notification opens only a path of this site (issue #1274)', () => {
    afterEach(() => {
        delete global.self.clients;
        delete global.self.registration;
    });

    it('keeps a path of this site, and refuses anything else', () => {
        expect(sw.internalNotificationPath('/calendrier/12?vue=mois')).toBe('/calendrier/12?vue=mois');
        for (const refused of [
            'https://exemple.org/', '//exemple.org', '/\\exemple.org', 'javascript:alert(1)',
            'calendrier', '', '/a\nb', null, 42,
        ]) {
            expect(sw.internalNotificationPath(refused)).toBeNull();
        }
    });

    it('a push whose address is another site is shown without one', async () => {
        const showNotification = vi.fn(() => Promise.resolve());
        global.self.registration = { showNotification };
        global.self.clients = { matchAll: vi.fn(() => Promise.resolve([])) };
        global.caches = storedRecipient('tag-of-the-account');

        const waits = [];
        const event = new Event('push');
        event.data = { json: () => ({
            title: 'Salut', body: 'Corps', url: 'https://exemple.org/', recipient: 'tag-of-the-account',
        }) };
        event.waitUntil = (promise) => waits.push(promise);
        global.self.dispatchEvent(event);
        await Promise.all(waits);

        expect(showNotification).toHaveBeenCalledWith('Salut', { body: 'Corps', data: { url: null } });
    });

    it('a click on a notification carrying another site opens the notification centre instead', async () => {
        const openWindow = vi.fn(() => Promise.resolve());
        global.self.clients = { matchAll: vi.fn(() => Promise.resolve([])), openWindow };

        const waits = [];
        const event = new Event('notificationclick');
        event.notification = { close: vi.fn(), data: { url: '//exemple.org' } };
        event.waitUntil = (promise) => waits.push(promise);
        global.self.dispatchEvent(event);
        await Promise.all(waits);

        expect(event.notification.close).toHaveBeenCalled();
        expect(openWindow).toHaveBeenCalledWith('/notifications');
    });

    it('a click on a notification whose page is already open brings that window forward (#1483)', async () => {
        const openWindow = vi.fn(() => Promise.resolve());
        const focus = vi.fn(() => Promise.resolve());
        const other = { url: new URL('/agenda', global.self.location.origin).href, focus: vi.fn() };
        const open = { url: new URL('/chefs/camps/sejours/7', global.self.location.origin).href, focus };
        global.self.clients = { matchAll: vi.fn(() => Promise.resolve([other, open])), openWindow };

        const waits = [];
        const event = new Event('notificationclick');
        event.notification = { close: vi.fn(), data: { url: '/chefs/camps/sejours/7' } };
        event.waitUntil = (promise) => waits.push(promise);
        global.self.dispatchEvent(event);
        await Promise.all(waits);

        expect(focus).toHaveBeenCalledTimes(1);
        expect(other.focus).not.toHaveBeenCalled();
        expect(openWindow).not.toHaveBeenCalled();
    });

    it('a click opens a window when no open one is on that page (#1483)', async () => {
        const openWindow = vi.fn(() => Promise.resolve());
        const other = { url: new URL('/agenda', global.self.location.origin).href, focus: vi.fn() };
        global.self.clients = { matchAll: vi.fn(() => Promise.resolve([other])), openWindow };

        const waits = [];
        const event = new Event('notificationclick');
        event.notification = { close: vi.fn(), data: { url: '/chefs/camps/sejours/7' } };
        event.waitUntil = (promise) => waits.push(promise);
        global.self.dispatchEvent(event);
        await Promise.all(waits);

        expect(other.focus).not.toHaveBeenCalled();
        expect(openWindow).toHaveBeenCalledWith('/chefs/camps/sejours/7');
    });

    it('a click on a notification of this site opens it', async () => {
        const openWindow = vi.fn(() => Promise.resolve());
        global.self.clients = { matchAll: vi.fn(() => Promise.resolve([])), openWindow };

        const waits = [];
        const event = new Event('notificationclick');
        event.notification = { close: vi.fn(), data: { url: '/notifications' } };
        event.waitUntil = (promise) => waits.push(promise);
        global.self.dispatchEvent(event);
        await Promise.all(waits);

        expect(openWindow).toHaveBeenCalledWith('/notifications');
    });
});

// ---------------------------------------------------------------------------
// Issue #1123: a push is shown only to the account it was sent to
// ---------------------------------------------------------------------------
describe('sw.js: the push recipient guard (issue #1123)', () => {
    const TAG = 'f'.repeat(64);
    let showNotification;
    let unsubscribe;
    let getSubscription;
    let client;

    beforeEach(() => {
        showNotification = vi.fn(() => Promise.resolve());
        unsubscribe = vi.fn(() => Promise.resolve(true));
        getSubscription = vi.fn(() => Promise.resolve({ unsubscribe }));
        client = { postMessage: vi.fn() };
        global.self.registration = { showNotification, pushManager: { getSubscription } };
        global.self.clients = { matchAll: vi.fn(() => Promise.resolve([client])) };
        global.navigator.setAppBadge = vi.fn(() => Promise.resolve());
    });

    afterEach(() => {
        delete global.self.clients;
        delete global.self.registration;
        delete global.navigator.setAppBadge;
        delete global.caches;
    });

    async function push(payload) {
        const waits = [];
        const event = new Event('push');
        event.data = payload === undefined ? null : { json: () => payload, text: () => String(payload) };
        event.waitUntil = (promise) => waits.push(promise);
        global.self.dispatchEvent(event);
        await Promise.all(waits);
    }

    const PAYLOAD = { title: 'Réunion des chefs', body: 'Samedi à 14 h', url: '/agenda', unread_count: 2 };

    function expectNeutralNoticeThenUnsubscribe() {
        expect(showNotification).toHaveBeenCalledTimes(1);
        expect(showNotification).toHaveBeenCalledWith('Nouvelle notification', {
            body: 'Connectez-vous pour la lire.',
            data: { url: '/' },
        });
        expect(unsubscribe).toHaveBeenCalledTimes(1);
        expect(showNotification.mock.invocationCallOrder[0]).toBeLessThan(unsubscribe.mock.invocationCallOrder[0]);
        // Nothing of the other account's: no count on the icon, no nudge.
        expect(global.navigator.setAppBadge).not.toHaveBeenCalled();
        expect(client.postMessage).not.toHaveBeenCalled();
    }

    it('shows the real notification, unchanged, when the tags match', async () => {
        global.caches = storedRecipient(TAG);

        await push({ ...PAYLOAD, recipient: TAG });

        expect(showNotification).toHaveBeenCalledWith('Réunion des chefs', {
            body: 'Samedi à 14 h',
            data: { url: '/agenda' },
        });
        expect(global.navigator.setAppBadge).toHaveBeenCalledWith(2);
        expect(client.postMessage).toHaveBeenCalledWith({ type: 'push-received', unreadCount: 2 });
        expect(unsubscribe).not.toHaveBeenCalled();
    });

    it('a tag whose session has expired is no longer believed', async () => {
        // A month without a visit: the session is gone server-side, and no
        // page or logout told the worker so.
        global.caches = storedRecipient(TAG, Date.now() - 1000);

        await push({ ...PAYLOAD, recipient: TAG });

        expectNeutralNoticeThenUnsubscribe();
    });

    it('a tag stored without an expiry is not believed', async () => {
        global.caches = createCachesFake({
            'offline-config': {
                'https://offline-config.internal/v1': {
                    json: () => Promise.resolve({ account_scope: '7', push_recipient_tag: TAG }),
                },
            },
        });

        await push({ ...PAYLOAD, recipient: TAG });

        expectNeutralNoticeThenUnsubscribe();
    });

    it('a config stored before the guard existed (no tag key at all) keeps the old behaviour', async () => {
        // Every installed app on update day: refusing here would blank and
        // unsubscribe all of them before any page could store a tag.
        global.caches = createCachesFake({
            'offline-config': {
                'https://offline-config.internal/v1': { json: () => Promise.resolve({ account_scope: '7' }) },
            },
        });

        await push({ ...PAYLOAD, recipient: TAG });

        expect(showNotification).toHaveBeenCalledWith('Réunion des chefs', {
            body: 'Samedi à 14 h',
            data: { url: '/agenda' },
        });
        expect(unsubscribe).not.toHaveBeenCalled();
    });

    it('a discretion-mode payload for the signed-in account is shown as sent', async () => {
        global.caches = storedRecipient(TAG);

        await push({ title: 'Nouvelle notification', body: '', url: '/notifications', recipient: TAG });

        expect(showNotification).toHaveBeenCalledWith('Nouvelle notification', {
            body: '',
            data: { url: '/notifications' },
        });
        expect(unsubscribe).not.toHaveBeenCalled();
    });

    it('shows the neutral notice and unsubscribes when the payload is for another account', async () => {
        global.caches = storedRecipient(TAG);

        await push({ ...PAYLOAD, recipient: 'e'.repeat(64) });

        expectNeutralNoticeThenUnsubscribe();
    });

    it('shows the neutral notice and unsubscribes when the payload names nobody', async () => {
        global.caches = storedRecipient(TAG);

        await push({ ...PAYLOAD });

        expectNeutralNoticeThenUnsubscribe();
    });

    it('shows the neutral notice and unsubscribes on a payload that is not JSON', async () => {
        global.caches = storedRecipient(TAG);
        const waits = [];
        const event = new Event('push');
        event.data = { json: () => { throw new SyntaxError('x'); }, text: () => 'texte brut' };
        event.waitUntil = (promise) => waits.push(promise);
        global.self.dispatchEvent(event);
        await Promise.all(waits);

        expectNeutralNoticeThenUnsubscribe();
    });

    it('shows the neutral notice and unsubscribes for a visitor (logged out: empty tag)', async () => {
        global.caches = storedRecipient('');

        await push({ ...PAYLOAD, recipient: TAG });

        expectNeutralNoticeThenUnsubscribe();
    });

    it('shows the neutral notice and unsubscribes when no page ever told the worker who is signed in', async () => {
        global.caches = storedRecipient(undefined);

        await push({ ...PAYLOAD, recipient: TAG });

        expectNeutralNoticeThenUnsubscribe();
    });

    it('an empty tag never matches an empty tag', async () => {
        global.caches = storedRecipient('');

        await push({ ...PAYLOAD, recipient: '' });

        expectNeutralNoticeThenUnsubscribe();
    });

    it('a store that cannot be read is a mismatch, not a crash', async () => {
        global.caches = { open: vi.fn(() => Promise.reject(new Error('quota'))) };

        await push({ ...PAYLOAD, recipient: TAG });

        expectNeutralNoticeThenUnsubscribe();
    });

    it('the neutral notice survives a device that has no subscription left, or cannot unsubscribe', async () => {
        global.caches = storedRecipient(TAG);
        getSubscription.mockImplementationOnce(() => Promise.resolve(null));
        await push({ ...PAYLOAD });
        expect(showNotification).toHaveBeenCalledTimes(1);

        unsubscribe.mockImplementationOnce(() => Promise.reject(new Error('nope')));
        await push({ ...PAYLOAD });
        expect(showNotification).toHaveBeenCalledTimes(2);
    });

    it('the stored tag is the one an offline-config message delivered, and a logout forgets it', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        const realResponse = global.Response;
        global.Response = class {
            constructor(body) { this.body = body; }
            json() { return Promise.resolve(JSON.parse(this.body)); }
        };

        try {
            const send = async (data) => {
                const waits = [];
                const event = new Event('message');
                event.data = data;
                Object.defineProperty(event, 'origin', { value: self.location.origin });
                event.waitUntil = (promise) => waits.push(promise);
                global.self.dispatchEvent(event);
                await Promise.all(waits);
            };

            await send({
                type: 'offline-config', account_scope: '7', consent: false, version: '1', push_recipient_tag: TAG,
                push_recipient_expires_at: Date.now() + 86400000,
            });
            await push({ ...PAYLOAD, recipient: TAG });
            expect(showNotification).toHaveBeenLastCalledWith('Réunion des chefs', expect.anything());
            expect(unsubscribe).not.toHaveBeenCalled();

            await send({ type: 'forget-push-recipient' });
            await expect(sw.getOfflineConfig()).resolves.toMatchObject({ account_scope: '7', push_recipient_tag: '' });

            await push({ ...PAYLOAD, recipient: TAG });
            expect(showNotification).toHaveBeenLastCalledWith('Nouvelle notification', expect.anything());
            expect(unsubscribe).toHaveBeenCalledTimes(1);
        } finally {
            global.Response = realResponse;
        }
    });

    it('a partial config (the cookie banner\'s « Tout refuser ») keeps the push recipient already stored', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        const realResponse = global.Response;
        global.Response = class {
            constructor(body) { this.body = body; }
            json() { return Promise.resolve(JSON.parse(this.body)); }
        };

        try {
            const send = async (data) => {
                const waits = [];
                const event = new Event('message');
                event.data = data;
                Object.defineProperty(event, 'origin', { value: self.location.origin });
                event.waitUntil = (promise) => waits.push(promise);
                global.self.dispatchEvent(event);
                await Promise.all(waits);
            };

            await send({
                type: 'offline-config', account_scope: '7', consent: true, version: '1', push_recipient_tag: '',
                push_recipient_expires_at: 0,
            });
            // The banner's partial message: no push fields at all.
            await send({
                type: 'offline-config', account_scope: '7', consent: false, version: '1', staleness_days: 30,
            });

            await expect(sw.getOfflineConfig()).resolves.toMatchObject({ push_recipient_tag: '', consent: false });
            await push({ ...PAYLOAD, recipient: TAG });
            expect(showNotification).toHaveBeenLastCalledWith('Nouvelle notification', expect.anything());
        } finally {
            global.Response = realResponse;
        }
    });

    it('a push arriving while the logout is still being written reads the forgotten tag, not the old one', async () => {
        const caches = createCachesFake();
        global.caches = caches;
        const realResponse = global.Response;
        global.Response = class {
            constructor(body) { this.body = body; }
            json() { return Promise.resolve(JSON.parse(this.body)); }
        };

        try {
            const dispatch = (data) => {
                const waits = [];
                const event = new Event('message');
                event.data = data;
                Object.defineProperty(event, 'origin', { value: self.location.origin });
                event.waitUntil = (promise) => waits.push(promise);
                global.self.dispatchEvent(event);
                return Promise.all(waits);
            };

            await dispatch({
                type: 'offline-config', account_scope: '7', consent: false, version: '1', push_recipient_tag: TAG,
                push_recipient_expires_at: Date.now() + 86400000,
            });

            // The logout's write is NOT awaited before the push lands.
            const logout = dispatch({ type: 'forget-push-recipient' });
            await push({ ...PAYLOAD, recipient: TAG });
            await logout;

            expect(showNotification).toHaveBeenCalledTimes(1);
            expect(showNotification).toHaveBeenLastCalledWith('Nouvelle notification', expect.anything());
        } finally {
            global.Response = realResponse;
        }
    });
});
