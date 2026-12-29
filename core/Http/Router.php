<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http;

class Router
{
    /**
     * The only accepted role_min values — same vocabulary as
     * Core\Security\Role and Core\Module\ModuleManifest::VALID_ROLES.
     *
     * @var string[]
     */
    private const VALID_ROLES = ['public', 'identified', 'intendant', 'chief', 'admin', 'superadmin'];

    /**
     * @var array<array{
     *     method: string,
     *     path: string,
     *     controllerClass: string,
     *     action: string,
     *     roleMin: string,
     *     breadcrumb: ?array{
     *         label: string,
     *         parents: array<string>,
     *         ancestors?: array<int, array{label: string, path: string}>
     *     }
     * }>
     */
    private array $routes = [];

    /** @var string[] Module IDs for routes that belong to modules */
    private array $moduleRoutes = [];

    /**
     * @param ?array{
     *     label: string,
     *     parents: array<string>,
     *     ancestors?: array<int, array{label: string, path: string}>
     * } $breadcrumb
     *   Optional breadcrumb declaration for this route (see partials/breadcrumb_bar.html.twig) — null when the
     *   route doesn't declare one, which is valid: the breadcrumb simply stops at the home icon for that page.
     *   `ancestors` names real ancestor PAGES by their own route path; see ancestorTrailFor() below.
     * @param ?string $moduleId the module declaring this route, or null when the application
     *   itself declares it. Recorded HERE rather than by a second registration method, because
     *   this is the one call every route in the application goes through — see
     *   getModuleForPath() for what happened when it was not.
     */
    public function addRoute(
        string $method,
        string $path,
        string $controllerClass,
        string $action,
        string $roleMin,
        ?array $breadcrumb = null,
        ?string $moduleId = null,
    ): void
    {
        // Required, not defaulted. SECURITY.md §3 promises "a route without
        // role_min is rejected at load time", and ModuleManifest enforces
        // exactly that for module routes — but a core route registered here
        // used to fall back to 'public', so forgetting the argument silently
        // published the route to anonymous visitors instead of failing. The
        // parameter is now mandatory (a missing one is a TypeError at boot),
        // and an unrecognised value is rejected below rather than being
        // quietly downgraded to 'public' by Role::fromString().
        if (!in_array($roleMin, self::VALID_ROLES, true)) {
            throw new \InvalidArgumentException(
                "Route {$method} {$path} declares an unknown role_min '{$roleMin}'."
            );
        }

        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => $path,
            'controllerClass' => $controllerClass,
            'action' => $action,
            'roleMin' => $roleMin,
            'breadcrumb' => $breadcrumb,
        ];

        if ($moduleId !== null) {
            $this->moduleRoutes[$path] = $moduleId;
        }
    }

    /**
     * The role floor of the GET route declared at exactly $path, or null
     * when no such route exists.
     *
     * Matched on the DECLARED path, textually — an ancestor is a concrete
     * list page ("/news", "/gallery"), never a pattern, so there is
     * nothing to resolve placeholders against. A path nobody declares
     * answers null and its breadcrumb step disappears, which is the
     * fail-safe direction: an ancestor from a module that was disabled,
     * or a path someone mistyped, silently stops being a link rather
     * than becoming a link to a 404.
     */
    public function roleMinForPath(string $path): ?string
    {
        foreach ($this->routes as $route) {
            if ($route['method'] === 'GET' && $route['path'] === $path) {
                return $route['roleMin'];
            }
        }

        return null;
    }

    /**
     * The page a GET route declares at exactly $path: its breadcrumb
     * label and its role floor, or null when nothing there renders a
     * page a visitor could be sent to.
     *
     * Deliberately narrow rather than a getter over the route table.
     * The one caller is Core\Help\HelpPageLinkResolver, which turns a
     * help topic's `paths` into the « aller sur la page » link, and it
     * needs exactly two facts about the target: what to call it, and who
     * may reach it. A generic accessor would hand every future caller
     * the controller class, the action and the breadcrumb parents as
     * well, and the route table would stop being private in practice.
     *
     * Three deliberate exclusions, each of them a page that cannot be
     * linked to:
     *
     * - a non-GET route (nothing to open),
     * - a path carrying a `{placeholder}` (matched textually, so a
     *   pattern never answers — a topic covering `/members/{id}` has no
     *   one member to point at),
     * - a route with no breadcrumb, which in this application is an API
     *   endpoint, a redirect target or a file stream, never a page.
     *
     * The role floor is returned rather than applied: this class knows
     * nothing about who is asking, and the caller compares it against
     * the viewer's role — the target route's floor, which is NOT
     * necessarily the help topic's own.
     *
     * @return ?array{label: string, roleMin: string}
     */
    public function pageAtPath(string $path): ?array
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== 'GET' || $route['path'] !== $path) {
                continue;
            }
            $label = $route['breadcrumb']['label'] ?? null;
            if ($label === null || $label === '') {
                return null;
            }

            return ['label' => $label, 'roleMin' => $route['roleMin']];
        }

        return null;
    }

    /**
     * The declared path of the first route answering at $path, whatever its
     * METHOD — or null when this application has nothing there.
     *
     * The question resolve() cannot answer: a path that only takes a POST
     * reads there as unknown to a GET, although it is taken. Asked by
     * Core\Url\Redirect\OccupiedPaths, for which « taken » is the point.
     */
    public function declaredPathFor(string $path): ?string
    {
        foreach ($this->routes as $route) {
            if (self::matchPath($route['path'], $path) !== null) {
                return $route['path'];
            }
        }

        return null;
    }

    /**
     * Whether a declared path — a route not registered here, read from the
     * manifest of a module that is switched off — would answer at $path, by
     * the very rules resolve() applies.
     */
    public static function patternMatches(string $declaredPath, string $path): bool
    {
        return self::matchPath($declaredPath, $path) !== null;
    }

    /**
     * The page a GET of $path would open: pageAtPath()'s answer for a real
     * address, `/news/128` included, where that one only knows declared
     * paths. Null for an address nothing serves, and for a route without a
     * breadcrumb label, which is not a page (see pageAtPath()).
     *
     * @return ?array{label: string, roleMin: string}
     */
    public function pageServing(string $path): ?array
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== 'GET' || self::matchPath($route['path'], $path) === null) {
                continue;
            }
            $label = $route['breadcrumb']['label'] ?? '';

            return $label === '' ? null : ['label' => $label, 'roleMin' => $route['roleMin']];
        }

        return null;
    }

    /**
     * The ancestor-page steps a route declares, resolved for one reader.
     *
     * A route's `breadcrumb.ancestors` names real pages the visitor came
     * from — « Actualités » above an article, « Inscriptions » above a
     * request — as `{label, path}` pairs, in outermost-first order. They
     * are the second nature of breadcrumb step, and the only one that is
     * a link: a `parents` entry names a MENU and opens it, because most
     * menu categories have no landing page at all and the ones that do
     * would send everyone to an arbitrarily chosen member of the set.
     *
     * Three rules, and they are why this lives here rather than in a
     * controller:
     *
     * - **The ancestor is fixed and declared statically.** A page
     *   reachable from several lists — an article opened from the public
     *   list, from the homepage column or from the management screen —
     *   shows one ancestor, chosen once. No referrer sniffing, no
     *   session state, no detection of the path actually walked.
     * - **A step the reader cannot reach disappears** rather than
     *   rendering a link to a 403. That is already how a menu entry
     *   behaves: visibility is a convenience, never a boundary
     *   (SECURITY.md §3), and the ancestor page keeps enforcing its own
     *   role_min whoever follows the link.
     * - **The link points at the bare list**, with no filters or search
     *   copied onto it. The browser's own back button already restores
     *   that state, since it lives in the URL; the two do different jobs
     *   and complicating a shared component for one of them is not worth
     *   it.
     *
     * @param ?array{
     *     label: string,
     *     parents: array<string>,
     *     ancestors?: array<int, array{label: string, path: string}>
     * } $breadcrumb
     * @return array<int, array{label: string, url: string}>
     */
    public function ancestorTrailFor(?array $breadcrumb, \Core\Security\Role $viewerRole): array
    {
        $trail = [];
        foreach ($breadcrumb['ancestors'] ?? [] as $ancestor) {
            $roleMin = $this->roleMinForPath($ancestor['path']);
            if ($roleMin === null || !$viewerRole->hasAccess(\Core\Security\Role::fromString($roleMin))) {
                continue;
            }
            $trail[] = ['label' => $ancestor['label'], 'url' => $ancestor['path']];
        }

        return $trail;
    }

    /**
     * The module that declared the route at exactly $path, or null for a
     * route the application itself declares.
     *
     * Keyed on the DECLARED path — `/members/{id}`, never `/members/42` —
     * so a resolved route answers it directly (see ResolvedRoute::$path).
     *
     * **This used to answer null for every route, always.** The table it
     * reads was filled only by registerModuleRoutes() below, which two
     * test suites exercised thoroughly and which the application never
     * called: ModuleManager::loadModule() registers a module's routes with
     * plain addRoute(). Nothing depended on the answer, so nothing said
     * so — until Modules\UsageStats did, and filed every page view of
     * every module under `core`. Ownership is now recorded by addRoute()
     * itself, which is the one call every route in the application goes
     * through.
     */
    public function getModuleForPath(string $path): ?string
    {
        return $this->moduleRoutes[$path] ?? null;
    }

    /**
     * Register routes from a module manifest, marking them as module
     * routes.
     *
     * A convenience over addRoute() for a caller holding a whole manifest,
     * and deliberately no more than that: it records ownership by passing
     * the module id to addRoute() rather than writing to the table itself,
     * so there is exactly one place that decides what "belongs to a
     * module" means.
     *
     * @param \Core\Module\ModuleManifest $manifest
     */
    public function registerModuleRoutes(\Core\Module\ModuleManifest $manifest): void
    {
        foreach ($manifest->routes as $route) {
            $this->addRoute(
                $route['method'],
                $route['path'],
                $route['controller'],
                $route['action'],
                $route['role_min'],
                $route['breadcrumb'] ?? null,
                $manifest->id
            );
        }
    }

    public function resolve(Request $request): ?ResolvedRoute
    {
        $requestMethod = $request->getMethod();
        $requestPath = $request->getPath();

        foreach ($this->routes as $route) {
            if ($route['method'] !== $requestMethod) {
                continue;
            }

            $params = self::matchPath($route['path'], $requestPath);

            if ($params !== null) {
                return new ResolvedRoute(
                    controllerClass: $route['controllerClass'],
                    action: $route['action'],
                    roleMin: $route['roleMin'],
                    params: $params,
                    breadcrumb: $route['breadcrumb'],
                    path: $route['path']
                );
            }
        }

        return null;
    }

    /**
     * A placeholder NAMED like a row identifier only ever matches digits.
     *
     * `{id}`, `{postId}`, `{comment_id}` — every one of the 230 such
     * placeholders in this application's route table is read by its
     * controller as `(int) $params[…]`, and that cast is a salvage
     * operation: `(int) '2-1'` is 2, so `/gallery/2-1/edit` used to edit
     * album 2. The visitor named no album; PHP picked one. It is the
     * same defect SECURITY.md § 35 describes for form fields, one layer
     * out.
     *
     * Enforced here rather than at those 230 call sites because here it
     * cannot be forgotten, and because the right answer for a malformed
     * identifier is exactly what the router already does with a path it
     * does not recognise: 404. No controller changes, no error path to
     * write, and a route that would have found nothing anyway now says
     * so before any code runs.
     *
     * The rule is the NAME, so there is no opt-out flag to get wrong: a
     * placeholder that is not an identifier is not named like one.
     * `/aide/{topic}` carries a help topic's slug, and says so.
     * `Tests\Core\Http\RouterIdentifierParametersTest` walks the real
     * route table and fails on an id-named placeholder that a
     * non-numeric value can still reach.
     */
    private static function placeholderPattern(string $name): string
    {
        $isIdentifier = $name === 'id'
            || str_ends_with($name, '_id')
            || (str_ends_with($name, 'Id') && $name !== 'Id');

        return $isIdentifier ? '\\d+' : '[^/]+';
    }

    /**
     * Match a route pattern against a request path, extracting parameters.
     *
     * @return array<string, string>|null Parameters if match, null otherwise
     */
    private static function matchPath(string $pattern, string $path): ?array
    {
        // **The literal parts are quoted, the placeholders are not.**
        //
        // This used to interpolate the declared path whole and replace only
        // the `{…}`, so every regex metacharacter left in the literal parts
        // kept its regex meaning — and this application declares plenty:
        // `/favicon.ico`, `/manifest.webmanifest`, `/pwa/icon-{size}.png`,
        // `/.well-known/carddav`, four `.ics` feeds, `{member_id}.vcf`.
        //
        // `.` matches any character, so every one of them already answered
        // addresses nobody declared: `/faviconXico`, `/manifest-webmanifest`,
        // `/calendar/feed/abcXics`. Not hypothetical, and not waiting on a
        // future route — live, on every one of those paths, and invisible
        // because nothing ever asked them a question they should refuse.
        //
        // It matters beyond tidiness because `resolve()` stops at the first
        // route that answers: an over-broad route shadows one declared
        // after it on a neighbouring address. A `#` is the other edge — it
        // closes the delimiter and breaks the route in silence.
        //
        // That matters beyond tidiness because `resolve()` stops at the
        // first route that answers: an over-broad route can shadow one
        // declared after it on a neighbouring address. It is not an
        // authorization bypass — `role_min` is checked on whichever route
        // wins — but a route's real reach should be the path it declares
        // and nothing more.
        //
        // Splitting on the placeholders and quoting what lies between is
        // what keeps the two apart: `preg_quote()` over the whole pattern
        // would escape the braces too, and quoting after substitution
        // would escape the groups this very callback builds.
        $regex = '';
        $offset = 0;
        preg_match_all('/\{([a-zA-Z_]+)\}/', $pattern, $placeholders, PREG_OFFSET_CAPTURE);

        foreach ($placeholders[0] as $index => [$whole, $at]) {
            $regex .= preg_quote(substr($pattern, $offset, $at - $offset), '#')
                . '(?P<' . $placeholders[1][$index][0] . '>'
                . self::placeholderPattern($placeholders[1][$index][0]) . ')';
            $offset = $at + strlen($whole);
        }

        $regex = '#^' . $regex . preg_quote(substr($pattern, $offset), '#') . '$#';

        if (preg_match($regex, $path, $matches)) {
            // Extract only named parameters
            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }
            return $params;
        }

        return null;
    }
}
