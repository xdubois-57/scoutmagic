<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Twig\Environment;

/**
 * GET /mes-locations/aplatissement-pdf.js — the module Web Worker that
 * flattens a renter's signed PDF in the manager's browser with MuPDF.js
 * (#1947), served here rather than as a static file so that its response
 * carries the worker's own Content-Security-Policy (issue #1955).
 *
 * A worker is not governed by the policy of the page that starts it: its
 * policy is the one of the response its script came with, and a static
 * file has none (public/.htaccess sets none, and could only say `'self'`,
 * which names every route of the site). Served here, through
 * Core\Http\Response, the policy reaches every host, mod_headers or not,
 * and names exact paths: the worker may load scripts from the MuPDF.js
 * directory and compile its WebAssembly (`'wasm-unsafe-eval'`, never
 * `'unsafe-eval'`), fetch the one `.wasm` file, and nothing else — no
 * other route of the site, no other origin. The page's own policy is
 * untouched. Isolation of a thread is not an origin: the worker still
 * shares the site's origin and cookies, which is why its connections are
 * named one by one.
 *
 * The script lives outside public/ (modules/rental/assets/js/), so this
 * route is the only way to load it, and the MuPDF.js address is written
 * in it (MUPDF_URL): the page's message no longer carries one.
 */
final class RentalFlattenWorkerController extends AbstractController
{
    /** Where the worker's script lives, outside the web root. */
    public const SCRIPT = __DIR__ . '/../../assets/js/pdf-flatten-worker.js';

    /** The MuPDF.js directory under the site's root; the worker's MUPDF_URL lives in it. */
    public const MUPDF_DIRECTORY = '/assets/vendor/mupdf/';

    /** The one file the worker fetches: the engine's WebAssembly. */
    public const MUPDF_WASM = self::MUPDF_DIRECTORY . 'mupdf-wasm.wasm';

    /**
     * @param string $baseUrl the configured `base_url` setting — the only
     *                        host the policy ever names
     */
    public function __construct(Environment $twig, private readonly string $baseUrl)
    {
        parent::__construct($twig);
    }

    /**
     * @param array<string, string> $params
     */
    public function script(Request $request, array $params): Response
    {
        $script = is_file(self::SCRIPT) ? file_get_contents(self::SCRIPT) : false;
        if ($script === false) {
            return $this->notFound();
        }

        return (new Response($script))
            ->setHeader('Content-Type', 'text/javascript; charset=utf-8')
            // The script changes with the release only, and the page asks
            // for it with the asset version (asset()); private because the
            // policy names the host it was asked through.
            ->setHeader('Cache-Control', 'private, max-age=86400')
            ->setContentSecurityPolicy(self::policyFor(self::originOf($request, $this->baseUrl)));
    }

    /**
     * The worker's whole policy. `$origin` is the site's origin
     * (`https://unite.example.org`), or an empty string when the request
     * did not say it in a form this trusts: the policy then names
     * `'self'`, wider (any path of the site) but never another origin.
     */
    public static function policyFor(string $origin): string
    {
        $scripts = $origin !== '' ? $origin . self::MUPDF_DIRECTORY : "'self'";
        $wasm = $origin !== '' ? $origin . self::MUPDF_WASM : "'self'";

        return "default-src 'none'; script-src {$scripts} 'wasm-unsafe-eval'; connect-src {$wasm}; "
            . "base-uri 'none'; form-action 'none'; frame-ancestors 'none'";
    }

    /**
     * The site's origin as `base_url` names it, or an empty string — the
     * `'self'` policy — when that cannot be said for this request.
     *
     * The host named is the configured one, never the request's: the Host
     * header is whatever the caller sent (ARCHITECTURE.md § `Http\SelfRequest`,
     * removed: « the rule outlives the class »), so it is only compared with
     * `base_url`'s host and port,
     * and a request that reached the site under another name gets `'self'`.
     * So does a `base_url` that is empty or not a plain host name or IPv4
     * address with an optional port: anything else could carry a `;` or a
     * space into the policy, and a bracketed IPv6 address is not a CSP
     * host-source (the grammar has no literal IPv6), so a policy naming one
     * would block MuPDF.js. The scheme is the one PHP saw: behind a TLS
     * terminator that is `http://`, which a browser also matches on
     * `https://` (a source upgrades, never downgrades), while `https://` on
     * a site reached over HTTP would match nothing.
     */
    public static function originOf(Request $request, string $baseUrl): string
    {
        $configured = parse_url(trim($baseUrl));
        $host = is_array($configured) ? ($configured['host'] ?? '') : '';
        if (isset($configured['port'])) {
            $host .= ':' . $configured['port'];
        }
        if (preg_match('/^[A-Za-z0-9.-]+(?::\d{1,5})?$/D', $host) !== 1) {
            return '';
        }

        $reached = $request->getServer('HTTP_HOST');
        if (!is_string($reached) || strcasecmp($reached, $host) !== 0) {
            return '';
        }

        return ($request->isHttps() ? 'https://' : 'http://') . strtolower($host);
    }
}
