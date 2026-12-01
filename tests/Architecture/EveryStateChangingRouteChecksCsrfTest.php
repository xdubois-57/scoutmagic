<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Every route that changes state checks a CSRF token, or is one of the
 * deliberate exceptions SECURITY.md §4 lists with what authenticates it
 * instead (issue #1537).
 *
 * The rule was written down and nothing held it: `POST /login/passkey/verify`
 * and the two address confirmations skipped the token for good reasons that
 * no list carried. Each route — every `module.json` route, every
 * `addRoute()` of public/index.php — is followed from its action through
 * the controller's own `$this->…()` calls, three deep, looking for
 * `guardCsrf()`, `guardCsrfJson()` or `CsrfGuard::validate…`.
 *
 * Both directions fail: a new route that reaches no check and is not listed
 * here and in §4, and a listed exception that now checks a token after all
 * (the list would then be documenting something that is no longer true).
 */
final class EveryStateChangingRouteChecksCsrfTest extends TestCase
{
    /**
     * Route => the text SECURITY.md §4 must hold for it.
     *
     * @var array<string, string>
     */
    private const DOCUMENTED_EXCEPTIONS = [
        'POST /api/webhook/github' => '`POST /api/webhook/github`',
        'POST /api/statistics' => '`POST /api/statistics`',
        'POST /api/support/tickets' => '`POST /api/support/tickets`',
        'POST /api/support/tickets/{reference}/archive' => '`POST /api/support/tickets/{reference}/archive`',
        'POST /api/support/tickets/{reference}/triage-extract'
            => '`POST /api/support/tickets/{reference}/triage-extract`',
        'POST /api/support/mail-probes' => '`POST /api/support/mail-probes`',
        'POST /mass-mail/unsubscribe/{id}' => '`POST /mass-mail/unsubscribe/{id}`',
        'PUT /carddav/staff/{member_id}.vcf' => '**The CardDAV routes**',
        'DELETE /carddav/staff/{member_id}.vcf' => '**The CardDAV routes**',
        'POST /api/connexion-non-securisee' => '`POST /api/connexion-non-securisee`',
        'POST /login/passkey/verify' => '`POST /login/passkey/verify`',
        'POST /members/emails/confirm/{id}' => '`POST /members/emails/confirm/{id}`',
        'POST /inscriptions/suivi/emails/confirm/{id}' => '`POST /inscriptions/suivi/emails/confirm/{id}`',
    ];

    private const CHECK = '/guardCsrf|CsrfGuard::validate/';

    public function testEveryStateChangingRouteChecksATokenOrIsADocumentedException(): void
    {
        $unchecked = [];
        $routes = self::stateChangingRoutes();
        foreach ($routes as $route => [$class, $action]) {
            $this->assertTrue(class_exists($class), $route . ' names a class that does not exist: ' . $class);
            $reflection = new \ReflectionClass($class);
            $this->assertTrue($reflection->hasMethod($action), $route . ' names a missing action ' . $action);
            if (!self::reachesACheck($reflection, $action, 3, [])) {
                $unchecked[] = $route;
            }
        }

        sort($unchecked);
        $documented = array_keys(self::DOCUMENTED_EXCEPTIONS);
        sort($documented);
        $this->assertGreaterThan(400, count($routes), 'the route scan found too few routes to be reading them all');
        $this->assertSame(
            $documented,
            $unchecked,
            'A state-changing route must check a CSRF token, or be a deliberate exception written down in '
                . 'SECURITY.md §4 and in DOCUMENTED_EXCEPTIONS here, with what authenticates it instead.'
        );
    }

    public function testEveryExceptionIsWrittenDownInSecurityMdSectionFour(): void
    {
        $security = (string) file_get_contents(dirname(__DIR__, 2) . '/SECURITY.md');
        $start = strpos($security, "\n## 4. CSRF");
        $end = strpos($security, "\n## 5.", (int) $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $section = substr($security, (int) $start, (int) $end - (int) $start);

        foreach (self::DOCUMENTED_EXCEPTIONS as $route => $text) {
            $this->assertStringContainsString($text, $section, $route . ' is not written down in SECURITY.md §4.');
        }
    }

    /**
     * @return array<string, array{class-string, string}> "METHOD /path" => [controller, action]
     */
    private static function stateChangingRoutes(): array
    {
        $root = dirname(__DIR__, 2);
        $routes = [];
        foreach (glob($root . '/modules/*/module.json') ?: [] as $file) {
            $manifest = json_decode((string) file_get_contents($file), true);
            foreach ($manifest['routes'] ?? [] as $route) {
                $routes[] = [$route['method'], $route['path'], $route['controller'], $route['action']];
            }
        }

        $index = (string) file_get_contents($root . '/public/index.php');
        preg_match_all('/^use ([A-Za-z0-9\\\\_]+);/m', $index, $imports);
        $short = [];
        foreach ($imports[1] as $name) {
            $short[substr($name, (int) strrpos($name, '\\') + 1)] = $name;
        }
        preg_match_all(
            "/addRoute\\(\\s*'([A-Z]+)',\\s*'([^']+)',\\s*\\\\?([A-Za-z0-9\\\\_]+)::class,\\s*'([A-Za-z0-9_]+)'/s",
            $index,
            $calls,
            PREG_SET_ORDER
        );
        foreach ($calls as [, $method, $path, $class, $action]) {
            $fqcn = str_contains($class, '\\') ? ltrim($class, '\\') : ($short[$class] ?? $class);
            $routes[] = [$method, $path, $fqcn, $action];
        }

        $stateChanging = [];
        foreach ($routes as [$method, $path, $class, $action]) {
            if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
                $stateChanging[$method . ' ' . $path] = [$class, $action];
            }
        }

        return $stateChanging;
    }

    /**
     * @param \ReflectionClass<object> $class
     * @param array<string, true> $seen
     */
    private static function reachesACheck(\ReflectionClass $class, string $method, int $depth, array $seen): bool
    {
        if (!$class->hasMethod($method) || isset($seen[$method])) {
            return false;
        }
        $seen[$method] = true;

        $reflection = $class->getMethod($method);
        $lines = file((string) $reflection->getFileName()) ?: [];
        $source = implode('', array_slice(
            $lines,
            (int) $reflection->getStartLine() - 1,
            (int) $reflection->getEndLine() - (int) $reflection->getStartLine() + 1
        ));
        $source = self::executableCode($source);
        if (self::callsACheck($source)) {
            return true;
        }
        if ($depth === 0) {
            return false;
        }

        preg_match_all('/\$this->([a-zA-Z_]+)\(/', $source, $calls);
        foreach (array_unique($calls[1]) as $callee) {
            if (self::reachesACheck($class, $callee, $depth - 1, $seen)) {
                return true;
            }
        }

        return false;
    }

    /** Only code that runs counts: a guard commented out, or named in a string, checks nothing. */
    public function testACommentedOutGuardDoesNotCountAndALiveOneDoes(): void
    {
        $this->assertFalse(self::callsACheck(self::executableCode(
            "{\n    // \$this->guardCsrf(\$request);\n"
                . "    /* CsrfGuard::validate(\$token); */\n    return \$this->done();\n}"
        )));
        $this->assertFalse(self::callsACheck(self::executableCode("{\n    \$log = 'guardCsrf skipped';\n}")));
        $this->assertTrue(self::callsACheck(self::executableCode(
            "{\n    if (\$r = \$this->guardCsrf(\$request)) { return \$r; }\n}"
        )));
    }

    private static function callsACheck(string $code): bool
    {
        return preg_match(self::CHECK, $code) === 1;
    }

    /** The source without its comments and with its string literals emptied. */
    private static function executableCode(string $source): string
    {
        $code = '';
        foreach (token_get_all('<?php ' . $source) as $token) {
            if (!is_array($token)) {
                $code .= $token;
                continue;
            }
            $code .= match ($token[0]) {
                T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT, T_ENCAPSED_AND_WHITESPACE => '',
                T_CONSTANT_ENCAPSED_STRING => "''",
                default => $token[1],
            };
        }

        return $code;
    }
}
