<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\Request;
use Core\Http\ResolvedRoute;
use Core\Http\Router;
use Core\Security\Role;
use Core\Module\ModuleManifest;
use PHPUnit\Framework\TestCase;

class RouterTest extends TestCase
{
    public function testExactPathMatchResolvesCorrectly(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/home', 'App\\Controller\\HomeController', 'index', 'public');

        $request = new Request('GET', '/home', [], [], [], []);
        $resolved = $router->resolve($request);

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertSame('App\\Controller\\HomeController', $resolved->controllerClass);
        $this->assertSame('index', $resolved->action);
        $this->assertSame([], $resolved->params);
    }

    public function testPathWithParameterExtractsTheParameter(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/members/{id}', 'App\\Controller\\MemberController', 'show', 'public');

        $request = new Request('GET', '/members/42', [], [], [], []);
        $resolved = $router->resolve($request);

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertSame('App\\Controller\\MemberController', $resolved->controllerClass);
        $this->assertSame('show', $resolved->action);
        $this->assertSame(['id' => '42'], $resolved->params);
    }

    public function testMultipleParametersExtracted(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/sections/{section}/members/{id}', 'App\\Controller\\MemberController', 'show', 'public');

        $request = new Request('GET', '/sections/baladins/members/7', [], [], [], []);
        $resolved = $router->resolve($request);

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertSame(['section' => 'baladins', 'id' => '7'], $resolved->params);
    }

    /**
     * **A route's reach is the path it declares, and nothing else.**
     *
     * `matchPath()` used to interpolate the declared path whole into
     * `#^…$#` and replace only the `{…}`, so every regex metacharacter
     * left in the literal parts kept its regex meaning — and this
     * application declares plenty. `.` matches any character, so each of
     * them already answered addresses nobody declared. Nothing caught it
     * because nothing ever asked those routes a question they should
     * refuse.
     *
     * It matters beyond tidiness because `resolve()` stops at the first
     * route that answers: an over-broad route shadows one declared after
     * it on a neighbouring address.
     */
    public function testADotInARouteIsADotAndNotAnyCharacter(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/members/{id}/contact.vcf', 'App\\Controller\\VCardController', 'show', 'public');

        $this->assertNotNull($router->resolve(new Request('GET', '/members/7/contact.vcf', [], [], [], [])));

        foreach (['/members/7/contactXvcf', '/members/7/contact-vcf', '/members/7/contact.vcfx'] as $path) {
            $this->assertNull(
                $router->resolve(new Request('GET', $path, [], [], [], [])),
                $path . ' was never declared'
            );
        }
    }

    /**
     * **The routes this application actually declares, not invented ones.**
     *
     * The assertion above proves the rule; this one proves it was already
     * being broken. Every path below is declared today — `public/index.php`
     * for the first three, a module manifest for the feeds — and
     * every probe beside it is an address nobody declared that the old
     * pattern answered.
     *
     * @param string $declared    a path this repository really registers
     * @param string $reachable   an address it must serve
     * @param string $unreachable one it used to serve and must refuse
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pathsThisApplicationDeclares')]
    public function testARealRouteOfThisApplicationRefusesTheNeighboursItUsedToAnswer(
        string $declared,
        string $reachable,
        string $unreachable
    ): void {
        $router = new Router();
        $router->addRoute('GET', $declared, 'App\\Controller\\SomeController', 'show', 'public');

        $this->assertNotNull(
            $router->resolve(new Request('GET', $reachable, [], [], [], [])),
            $declared . ' must still serve ' . $reachable
        );
        $this->assertNull(
            $router->resolve(new Request('GET', $unreachable, [], [], [], [])),
            $unreachable . ' was never declared'
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function pathsThisApplicationDeclares(): array
    {
        return [
            '/favicon.ico' => [
                '/favicon.ico', '/favicon.ico', '/faviconXico',
            ],
            '/manifest.webmanifest' => [
                '/manifest.webmanifest', '/manifest.webmanifest', '/manifest-webmanifest',
            ],
            '/pwa/icon-{size}.png' => [
                '/pwa/icon-{size}.png', '/pwa/icon-192.png', '/pwa/icon-192Xpng',
            ],
            '/.well-known/carddav' => [
                '/.well-known/carddav', '/.well-known/carddav', '/Xwell-known/carddav',
            ],
            '/calendar/feed/{token}.ics' => [
                '/calendar/feed/{token}.ics', '/calendar/feed/abc.ics', '/calendar/feed/abcXics',
            ],
            '/carddav/staff/{member_id}.vcf' => [
                '/carddav/staff/{member_id}.vcf', '/carddav/staff/7.vcf', '/carddav/staff/7Xvcf',
            ],
        ];
    }

    /**
     * And the one that breaks a route in silence: `#` is the delimiter, so
     * a path carrying one used to close the pattern early. The route then
     * matched something else entirely, or nothing at all, with no error
     * anywhere to say so.
     */
    public function testADelimiterInARoutePathDoesNotEndThePattern(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/aide/faq#top', 'App\\Controller\\HelpController', 'faq', 'public');

        $this->assertNotNull($router->resolve(new Request('GET', '/aide/faq#top', [], [], [], [])));
        $this->assertNull($router->resolve(new Request('GET', '/aide/faq', [], [], [], [])));
    }

    /**
     * The other metacharacters, on the quantifiers that would silently
     * widen or narrow a route.
     *
     * @param string $declared the route as it is written
     * @param string $reachable an address it must answer
     * @param string $unreachable one it must not
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pathsCarryingMetacharacters')]
    public function testEveryMetacharacterInAPathIsALiteral(
        string $declared,
        string $reachable,
        string $unreachable
    ): void {
        $router = new Router();
        $router->addRoute('GET', $declared, 'App\\Controller\\SomeController', 'show', 'public');

        $this->assertNotNull(
            $router->resolve(new Request('GET', $reachable, [], [], [], [])),
            $declared . ' must answer ' . $reachable
        );
        $this->assertNull(
            $router->resolve(new Request('GET', $unreachable, [], [], [], [])),
            $declared . ' must not answer ' . $unreachable
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function pathsCarryingMetacharacters(): array
    {
        return [
            // Without quoting, `a+` matches "aaa" and not "a+".
            'a plus'         => ['/tags/c++',        '/tags/c++',        '/tags/ccc'],
            // `(x)` is a group, so the parentheses would vanish.
            'parentheses'    => ['/docs/note(1)',    '/docs/note(1)',    '/docs/note1'],
            // `?` makes the preceding character optional.
            'a question mark' => ['/faq/why?',       '/faq/why?',        '/faq/wh'],
            // `*` lets the preceding character repeat or disappear.
            'a star'         => ['/files/v*',        '/files/v*',        '/files/'],
            // A character class swallows the brackets and matches one of
            // the letters inside.
            'square brackets' => ['/set/[abc]',      '/set/[abc]',       '/set/b'],
        ];
    }

    public function testUnknownPathReturnsNull(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/home', 'App\\Controller\\HomeController', 'index', 'public');

        $request = new Request('GET', '/unknown', [], [], [], []);
        $resolved = $router->resolve($request);

        $this->assertNull($resolved);
    }

    public function testMethodMismatchReturnsNull(): void
    {
        $router = new Router();
        $router->addRoute('POST', '/submit', 'App\\Controller\\FormController', 'submit', 'public');

        $request = new Request('GET', '/submit', [], [], [], []);
        $resolved = $router->resolve($request);

        $this->assertNull($resolved);
    }

    public function testRoleMinIsPreservedInResolvedRoute(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/admin', 'App\\Controller\\AdminController', 'dashboard', 'admin');

        $request = new Request('GET', '/admin', [], [], [], []);
        $resolved = $router->resolve($request);

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertSame('admin', $resolved->roleMin);
    }

    /**
     * role_min is mandatory, not defaulted. SECURITY.md §3 promises a route
     * without one is rejected at load time — ModuleManifest enforced that
     * for module routes, but a core route registered straight on the Router
     * used to silently fall back to 'public', so a forgotten argument
     * published the route to anonymous visitors instead of failing loudly.
     */
    public function testRoleMinIsMandatory(): void
    {
        $router = new Router();

        $this->expectException(\ArgumentCountError::class);
        // @phpstan-ignore-next-line arguments.count — that is exactly the mistake under test
        $router->addRoute('GET', '/page', 'App\\Controller\\PageController', 'index');
    }

    public function testAnUnknownRoleMinIsRejectedRatherThanTreatedAsPublic(): void
    {
        $router = new Router();

        $this->expectException(\InvalidArgumentException::class);
        // Role::fromString() maps anything unrecognised to PUBLIC, so a typo
        // in a role name would otherwise open the route to everyone.
        $router->addRoute('GET', '/page', 'App\\Controller\\PageController', 'index', 'cheif');
    }

    public function testAValidRoleMinIsCarriedOntoTheResolvedRoute(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/page', 'App\\Controller\\PageController', 'index', 'chief');

        $resolved = $router->resolve(new Request('GET', '/page', [], [], [], []));

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertSame('chief', $resolved->roleMin);
    }

    public function testBreadcrumbDefaultsToNull(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/page', 'App\\Controller\\PageController', 'index', 'public');

        $request = new Request('GET', '/page', [], [], [], []);
        $resolved = $router->resolve($request);

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertNull($resolved->breadcrumb);
    }

    /**
     * Router::resolve() still takes the FIRST pattern that matches, with
     * no literal-vs-wildcard preference — so an earlier all-wildcard-tail
     * route can still absorb a request meant for a later, more specific
     * one. That is the mechanism behind the real incident this test's
     * sibling in Tests\Core\Module\ModuleManifestTest rejects at the
     * module.json level.
     *
     * It survives only for placeholders that are NOT named like row
     * identifiers — see the next test for why, and
     * Core\Http\Router::placeholderPattern for the rule.
     */
    public function testAnEarlierWildcardRouteStillShadowsALaterLiteralOne(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/x/{slug}/{token}', 'App\\Controller\\ByTokenController', 'show', 'public');
        $router->addRoute('GET', '/x/demande/{slug}', 'App\\Controller\\LinkedController', 'show', 'public');

        $resolved = $router->resolve(new Request('GET', '/x/demande/42', [], [], [], []));

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        // The wrong controller wins, with "demande" bound to {slug}
        // instead of ever reaching LinkedController — exactly what a real
        // visitor hit as a plain 404 with no clue why.
        $this->assertSame('App\\Controller\\ByTokenController', $resolved->controllerClass);
        $this->assertSame(['slug' => 'demande', 'token' => '42'], $resolved->params);
    }

    /**
     * ...and does NOT survive when the wildcard is named like an
     * identifier, which is the shape the real incident had:
     * `/inscriptions/suivi/{id}/{token}` swallowing
     * `/inscriptions/suivi/demande/{id}`.
     *
     * An identifier-named placeholder matches digits only, so "demande"
     * is not a candidate `{id}` at all and the literal route it was meant
     * for wins on its own. That is a side effect of a rule introduced for
     * a different reason — an id must be digits so `(int) '2-1'` cannot
     * silently pick row 2 (SECURITY.md § 35) — and it is worth a test of
     * its own, because it is the kind of property that gets removed by
     * accident when somebody loosens the pattern for an unrelated need.
     */
    public function testAnIdentifierWildcardCannotShadowALiteralSegment(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/x/{id}/{token}', 'App\\Controller\\ByTokenController', 'show', 'public');
        $router->addRoute('GET', '/x/demande/{id}', 'App\\Controller\\LinkedController', 'show', 'public');

        $resolved = $router->resolve(new Request('GET', '/x/demande/42', [], [], [], []));

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertSame('App\\Controller\\LinkedController', $resolved->controllerClass);
        $this->assertSame(['id' => '42'], $resolved->params);

        // And the wildcard route still works for what it was for.
        $byToken = $router->resolve(new Request('GET', '/x/7/abc', [], [], [], []));
        $this->assertInstanceOf(ResolvedRoute::class, $byToken);
        $this->assertSame('App\\Controller\\ByTokenController', $byToken->controllerClass);
    }

    /**
     * The real incident, end to end, through the real module.json: a
     * family clicking their pending request in "Espace membres" hit
     * "/inscriptions/suivi/demande/{id}", and until module.json's routes
     * were reordered, that request was silently swallowed by "/inscriptions/
     * suivi/{id}/{token}" (declared earlier at the time) — bound to
     * TrackingController::showByToken with id="demande", producing a plain
     * 404 that gave no hint the actual route existed and was misrouted.
     */
    public function testRegistrationModuleDoesNotShadowItsOwnLinkedTrackingRoute(): void
    {
        $manifest = ModuleManifest::fromFile(dirname(__DIR__, 3) . '/modules/registration/module.json');
        $router = new Router();
        $router->registerModuleRoutes($manifest);

        $resolved = $router->resolve(new Request('GET', '/inscriptions/suivi/demande/42', [], [], [], []));

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertSame('Modules\\Registration\\Controller\\TrackingController', $resolved->controllerClass);
        $this->assertSame('showLinked', $resolved->action);
        $this->assertSame(['id' => '42'], $resolved->params);
    }

    public function testBreadcrumbIsPreservedInResolvedRoute(): void
    {
        $router = new Router();
        $router->addRoute(
            'GET',
            '/chefs/staffs',
            'App\\Controller\\StaffsController',
            'index',
            'intendant',
            ['label' => 'Staffs', 'parents' => ['Espace animateurs']]
        );

        $request = new Request('GET', '/chefs/staffs', [], [], [], []);
        $resolved = $router->resolve($request);

        $this->assertInstanceOf(ResolvedRoute::class, $resolved);
        $this->assertSame(['label' => 'Staffs', 'parents' => ['Espace animateurs']], $resolved->breadcrumb);
    }

    /**
     * A declared ancestor page becomes a real breadcrumb link once the
     * reader's role clears the ancestor route's own floor.
     */
    public function testAncestorTrailResolvesADeclaredAncestorPage(): void
    {
        $router = $this->routerWithNewsRoutes();

        $trail = $router->ancestorTrailFor(
            ['label' => 'Actualité', 'parents' => [], 'ancestors' => [['label' => 'Actualités', 'path' => '/news/manage']]],
            Role::CHIEF
        );

        $this->assertSame([['label' => 'Actualités', 'url' => '/news/manage']], $trail);
    }

    /**
     * Visibility is a convenience, never a boundary (SECURITY.md §3): a
     * reader below the ancestor's role_min loses the STEP, not the page —
     * a link to a 403 would be worse than no link at all.
     */
    public function testAncestorTheReaderCannotReachDisappearsRatherThanLinkingToA403(): void
    {
        $router = $this->routerWithNewsRoutes();

        $trail = $router->ancestorTrailFor(
            ['label' => 'Actualité', 'parents' => [], 'ancestors' => [['label' => 'Actualités', 'path' => '/news/manage']]],
            Role::IDENTIFIED
        );

        $this->assertSame([], $trail);
    }

    /**
     * Fail-safe direction: an ancestor whose module was disabled (so its
     * route is not registered at all) stops being a link rather than
     * becoming a link to a 404.
     */
    public function testAncestorPointingAtNoDeclaredRouteDisappears(): void
    {
        $router = $this->routerWithNewsRoutes();

        $trail = $router->ancestorTrailFor(
            ['label' => 'Actualité', 'parents' => [], 'ancestors' => [['label' => 'Galerie', 'path' => '/gallery']]],
            Role::SUPERADMIN
        );

        $this->assertSame([], $trail);
    }

    public function testAncestorTrailKeepsTheDeclaredOrderAndDropsOnlyWhatIsUnreachable(): void
    {
        $router = $this->routerWithNewsRoutes();

        $trail = $router->ancestorTrailFor(
            ['label' => 'Réponses', 'parents' => [], 'ancestors' => [
                ['label' => 'Actualités', 'path' => '/news'],
                ['label' => 'Gestion', 'path' => '/news/manage'],
            ]],
            Role::IDENTIFIED
        );

        $this->assertSame([['label' => 'Actualités', 'url' => '/news']], $trail);
    }

    public function testARouteDeclaringNoAncestorsGetsAnEmptyTrail(): void
    {
        $router = $this->routerWithNewsRoutes();

        $this->assertSame([], $router->ancestorTrailFor(['label' => 'Actualité', 'parents' => []], Role::ADMIN));
        $this->assertSame([], $router->ancestorTrailFor(null, Role::ADMIN));
    }

    public function testRoleMinForPathMatchesTheDeclaredPathOnly(): void
    {
        $router = $this->routerWithNewsRoutes();

        $this->assertSame('public', $router->roleMinForPath('/news'));
        $this->assertSame('chief', $router->roleMinForPath('/news/manage'));
        // A concrete URL that a pattern would match is not a declared
        // path — an ancestor is always a real list page.
        $this->assertNull($router->roleMinForPath('/news/12'));
    }

    public function testPageAtPathAnswersOnlyForALabelledGetPage(): void
    {
        // The narrow accessor Core\Help\HelpPageLinkResolver reads: what
        // to call the page, and who may open it. Nothing else about the
        // route table leaves this class.
        $router = new Router();
        $router->addRoute('GET', '/news', 'App\\Controller\\NewsController', 'index', 'public', ['label' => 'Actualités', 'parents' => []]);
        $router->addRoute('GET', '/news/{id}', 'App\\Controller\\NewsController', 'show', 'public', ['label' => 'Actualité', 'parents' => []]);
        $router->addRoute('GET', '/api/news', 'App\\Controller\\NewsController', 'feed', 'public');
        $router->addRoute('POST', '/news/save', 'App\\Controller\\NewsController', 'save', 'chief', ['label' => 'Actualités', 'parents' => []]);

        $this->assertSame(['label' => 'Actualités', 'roleMin' => 'public'], $router->pageAtPath('/news'));
        // A pattern is matched textually — there is no one article to open.
        $this->assertNull($router->pageAtPath('/news/12'));
        // No breadcrumb: an API endpoint, not a page.
        $this->assertNull($router->pageAtPath('/api/news'));
        // A POST route is not somewhere to send a reader.
        $this->assertNull($router->pageAtPath('/news/save'));
        $this->assertNull($router->pageAtPath('/nowhere'));
    }

    private function routerWithNewsRoutes(): Router
    {
        $router = new Router();
        $router->addRoute('GET', '/news', 'App\\Controller\\NewsController', 'index', 'public');
        $router->addRoute('GET', '/news/manage', 'App\\Controller\\NewsController', 'manage', 'chief');
        $router->addRoute('GET', '/news/{id}', 'App\\Controller\\NewsController', 'show', 'public');

        return $router;
    }

    public function testAnAddressIsDeclaredWhateverItsMethod(): void
    {
        $router = new Router();
        $router->addRoute('POST', '/things/{id}/archive', 'C', 'archive', 'public');

        $this->assertNull($router->resolve(new Request('GET', '/things/4/archive', [], [], [], [])));
        $this->assertSame('/things/{id}/archive', $router->declaredPathFor('/things/4/archive'));
        $this->assertNull($router->declaredPathFor('/things/four/archive'));
        $this->assertTrue(Router::patternMatches('/things/{id}', '/things/4'));
        $this->assertFalse(Router::patternMatches('/things/{id}', '/things'));
    }

    public function testThePageServingAnAddressIsAGetRouteWithALabel(): void
    {
        $router = new Router();
        $router->addRoute('POST', '/things/{id}', 'C', 'save', 'public', ['label' => 'Saved', 'parents' => []]);
        $router->addRoute('GET', '/things/{id}', 'C', 'show', 'chief', ['label' => 'Thing', 'parents' => []]);
        $router->addRoute('GET', '/things/{id}/export', 'C', 'export', 'chief');

        $this->assertSame(['label' => 'Thing', 'roleMin' => 'chief'], $router->pageServing('/things/4'));
        $this->assertNull($router->pageServing('/things/4/export'));
        $this->assertNull($router->pageServing('/absent'));
    }
}
