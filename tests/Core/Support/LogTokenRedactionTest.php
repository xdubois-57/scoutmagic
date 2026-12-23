<?php

declare(strict_types=1);

namespace Tests\Core\Support;

use Core\Support\LogTokenRedaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 3) . '/scripts/authz-support.php';

/**
 * What a server log line keeps, and loses, on its way into the support
 * package (ARCHITECTURE.md §8.48, SECURITY.md §12).
 *
 * Both halves matter: a token that survives hands a unit's access to
 * whoever reads the archive; a line reduced to noise hands the support
 * nothing to diagnose. Every token and host here is made up.
 */
class LogTokenRedactionTest extends TestCase
{
    private const MAGIC = 'f00dfeed0123456789abcdef0123456789abcdef0123456789abcdef01234567';

    /**
     * Placeholders that are not identifiers and are NOT capabilities, with
     * the reason. A new placeholder name has to be added here or to
     * LogTokenRedaction (SECRET_PLACEHOLDERS / TOKENISED_ROUTES) — the test
     * below fails until somebody decides which.
     *
     * @var array<string, string>
     */
    private const NOT_SECRET_PLACEHOLDERS = [
        'template' => 'an e-mail template key, from a closed list',
        'importer' => 'a data-migration importer key',
        'platform' => 'a social-network key',
        'lane' => 'an outbound-mail lane key',
        'kind' => 'a closed list of kinds',
        'version' => 'a published version number',
        'size' => 'an icon size',
        'variant' => 'an image variant name, after the file id',
        'type' => 'a closed list of types',
        'topic' => 'a help topic slug',
        'page' => 'a leadership page key',
        'document' => 'a rental template document key',
        'reference' => 'a support ticket reference (authenticated by a header) or a news id',
        'entity_type' => 'a closed list of entity types',
        'step' => 'a getting-started step, from a closed list (GettingStartedStep)',
    ];

    /**
     * `{slug}` is a capability under `/documents/` (an unlisted document's
     * address carries 48 random bits) and a public name elsewhere.
     */
    private const PUBLIC_SLUG_PREFIXES = ['/locations/', '/mes-locations/'];

    public function testAnAccessLogLineKeepsWhatDiagnosesAndLosesTheToken(): void
    {
        $line = '203.0.113.5 - - [07/Dec/2026:09:10:13 +0100] "GET /auth/verify?token=' . self::MAGIC
            . '&id=12 HTTP/1.1" 302 512 "https://example.org/r/aboardtoken?tab=x" "Mozilla/5.0 (X11; Linux x86_64)'
            . ' AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36"';

        $this->assertSame(
            '203.0.113.5 - - [07/Dec/2026:09:10:13 +0100] "GET /auth/verify?token=[jeton]&id=12 HTTP/1.1" 302 512'
            . ' "https://example.org/r/[jeton]?tab=[jeton]" "Mozilla/5.0 (X11; Linux x86_64)'
            . ' AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36"',
            LogTokenRedaction::redact($line)
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function tokenisedUrls(): array
    {
        return [
            'personal calendar feed' => ['/calendar/feed/personal/abcdef.ics', '/calendar/feed/personal/[jeton].ics'],
            'unit calendar feed' => ['/calendar/feed/unit/abcdef.ics', '/calendar/feed/unit/[jeton].ics'],
            'section calendar feed' => ['/calendar/feed/abcdef.ics', '/calendar/feed/[jeton].ics'],
            'held document' => ['/document/telecharger/abcdef', '/document/telecharger/[jeton]'],
            'unlisted document' => ['/documents/pv-ag-a7f3c90b41e2', '/documents/[jeton]'],
            'file' => ['/files/AbCdEfGhIjKlMnOpQrStUv/thumbnail', '/files/[jeton]/thumbnail'],
            'payment QR' => ['/finance/qr/12/abcdef', '/finance/qr/12/[jeton]'],
            'registration follow-up' => ['/inscriptions/suivi/12/abcdef', '/inscriptions/suivi/12/[jeton]'],
            'rental follow-up' => ['/locations/suivi/12/abcdef/contrat-signe.pdf', '/locations/suivi/12/[jeton]/contrat-signe.pdf'],
            // « Envoyer un message » from the tracking page (#1966, lot C).
            'rental message' => ['/locations/suivi/12/abcdef/message', '/locations/suivi/12/[jeton]/message'],
            'rental follow-up page' => ['/locations/suivi/12/abcdef/coordonnees', '/locations/suivi/12/[jeton]/coordonnees'],
            'rental contract to sign' => ['/locations/suivi/12/abcdef/contrat.pdf', '/locations/suivi/12/[jeton]/contrat.pdf'],
            'news QR' => ['/news/qr/7/abcdef', '/news/qr/7/[jeton]'],
            'shared card' => ['/partage/carte/abcdef', '/partage/carte/[jeton]'],
            'shared page' => ['/partage/abcdef/carte.jpg', '/partage/[jeton]/carte.jpg'],
            'retro board' => ['/r/abcdef/poll', '/r/[jeton]/poll'],
            'short link' => ['/s/abcdef', '/s/[jeton]'],
            'e-mail confirmation' => ['/members/emails/confirm/12?token=abcdef', '/members/emails/confirm/12?token=[jeton]'],
            'unsubscribe' => ['/mass-mail/unsubscribe/12?token=abcdef', '/mass-mail/unsubscribe/12?token=[jeton]'],
            'OAuth return' => ['/config/reseaux-sociaux/x/retour?code=abc&state=def', '/config/reseaux-sociaux/x/retour?code=[jeton]&state=[jeton]'],
            'upload key' => ['/upload?key=abcdef&return=/x', '/upload?key=[jeton]&return=[jeton]'],
            'fragment' => ['/password-reset/12#abcdef', '/password-reset/12#[jeton]'],
            'a token shape on an unknown route' => ['/zz/Zx81secretTokenValue0000', '/zz/[jeton]'],
            'an address in a path' => ['/x/someone@example.org', '/x/[jeton]'],
        ];
    }

    #[DataProvider('tokenisedUrls')]
    public function testEveryTokenShapeIsMaskedInAPathAndInAReferer(string $path, string $expected): void
    {
        $this->assertSame('"GET ' . $expected . ' HTTP/1.1"', LogTokenRedaction::redact('"GET ' . $path . ' HTTP/1.1"'));
        $this->assertSame(
            'referer: https://example.org' . $expected,
            LogTokenRedaction::redact('referer: https://example.org' . $path)
        );
    }

    /** @return array<string, array{0: string}> */
    public static function untouchedLines(): array
    {
        return [
            'a plain request' => ['203.0.113.5 - - [07/Dec/2026:09:10:13 +0100] "GET /members/42/edit?page=2 HTTP/1.1" 200 1234 "-" "-"'],
            'a rental listing' => ['"GET /locations/grand-local/demande HTTP/1.1" 200'],
            'a PHP error with a file path' => ['[07-Dec-2026 09:10:13 Europe/Brussels] PHP Warning: Undefined index in /var/www/core/Http/Router.php:120'],
            'an Apache error line' => ['[Mon Dec 7 09:10:13.000000 2026] [proxy_fcgi:error] [pid 12:tid 34] [client 203.0.113.5:4567] AH01071: Got error'],
            'a namespaced class' => ['Uncaught TypeError: Modules\\Rental\\Service\\RentalService::book(): Argument #1'],
            'a short commit and a version' => ['ScoutMagic 1.0.41 commit 3f2a9c1 on PHP 8.4.28'],
        ];
    }

    #[DataProvider('untouchedLines')]
    public function testALineWithoutATokenIsLeftAsItWas(string $line): void
    {
        $this->assertSame($line, LogTokenRedaction::redact($line));
    }

    public function testTokensOutsideAUrlAreMaskedToo(): void
    {
        $out = LogTokenRedaction::redact(
            'session ' . self::MAGIC . ' id AbCdEfGhIjKlMnOpQrStUv12 then token=abc.def and access_token=xyz'
        );

        $this->assertSame('session [jeton] id [jeton] then token=[jeton] and access_token=[jeton]', $out);
    }

    public function testAJsonEscapedUrlIsMaskedAndStaysEscaped(): void
    {
        $out = LogTokenRedaction::redact('{"url":"https:\\/\\/example.org\\/r\\/aboardtoken\\/poll?x=secret1"}');

        $this->assertSame('{"url":"https:\\/\\/example.org\\/r\\/[jeton]\\/poll?x=[jeton]"}', $out);
    }

    public function testAQueryOrAFragmentRightAfterTheHostIsMasked(): void
    {
        // No path between the host and the query: the escaped form used to
        // take the query for a part of the authority and copy it as it was.
        foreach (['{"url":"https:\\/\\/example.org?t=Abc123SecretValue"}', 'GET //example.org?t=Abc123SecretValue', 'https://example.org?t=Abc123SecretValue'] as $line) {
            $redacted = LogTokenRedaction::redact($line);
            $this->assertStringNotContainsString('Abc123SecretValue', $redacted, $line);
            $this->assertStringContainsString('example.org', $redacted, $line);
        }
        $fragment = LogTokenRedaction::redact('{"url":"https:\\/\\/example.org#Abc123SecretValue"}');
        $this->assertStringNotContainsString('Abc123SecretValue', $fragment);
        $this->assertStringContainsString('example.org', $fragment);
    }

    public function testADoubledLeadingSlashDoesNotHideATokenisedRoute(): void
    {
        // A six-letter short code is masked by its route alone: the first
        // segment must not be taken for a host and dropped before matching.
        $this->assertSame(
            '"GET //s/[jeton] HTTP/1.1" 302',
            LogTokenRedaction::redact('"GET //s/aB3xYz HTTP/1.1" 302')
        );
        $this->assertSame(
            '"GET ///r/[jeton]/poll?x=[jeton] HTTP/1.1" 200',
            LogTokenRedaction::redact('"GET ///r/aboardtoken/poll?x=secret1 HTTP/1.1" 200')
        );
        $this->assertSame(
            'referer: https://example.org//s/[jeton]',
            LogTokenRedaction::redact('referer: https://example.org//s/aB3xYz')
        );
        $this->assertSame(
            '{"url":"\\/\\/s\\/[jeton]"}',
            LogTokenRedaction::redact('{"url":"\\/\\/s\\/aB3xYz"}')
        );
        // The host reading still stands when no route claims the path.
        $this->assertSame(
            '{"url":"https:\\/\\/example.org\\/s\\/[jeton]"}',
            LogTokenRedaction::redact('{"url":"https:\\/\\/example.org\\/s\\/aB3xYz"}')
        );
    }

    public function testCredentialsInAnAuthorityAreMasked(): void
    {
        $this->assertSame(
            'https://[jeton]@example.org/x',
            LogTokenRedaction::redact('https://user:pass@example.org/x')
        );
    }

    public function testRedactingTwiceChangesNothingMore(): void
    {
        $once = LogTokenRedaction::redact('"GET /r/abcdef?token=xyz#frag HTTP/1.1" referer: https://example.org/s/abc');

        $this->assertSame($once, LogTokenRedaction::redact($once));
    }

    public function testALineThatIsNotUtf8IsStillRedacted(): void
    {
        $out = LogTokenRedaction::redact("\xE9t\xE9 \"GET /r/abcdef HTTP/1.1\"");

        $this->assertSame("\xE9t\xE9 \"GET /r/[jeton] HTTP/1.1\"", $out);
    }

    /**
     * The invariant that keeps a new tokenised route from being forgotten:
     * every placeholder of the REAL route table (core and every module) is
     * an identifier, a classified non-secret, or a secret that the redaction
     * masks — checked by sending the route itself, filled with a token that
     * looks like a word, through redact().
     */
    public function testEveryTokenisedRouteOfTheRealRouteTableIsMasked(): void
    {
        $routes = \authzRoutes();
        $this->assertGreaterThan(100, count($routes), 'the real route table, not an empty one');

        $checked = 0;
        foreach ($routes as $route) {
            $path = $route['path'];
            if (preg_match_all('/\{([a-zA-Z_]+)\}/', $path, $m) === 0) {
                continue;
            }

            $secret = false;
            foreach ($m[1] as $name) {
                if ($name === 'id' || str_ends_with($name, '_id') || str_ends_with($name, 'Id')) {
                    continue;
                }
                if ($name === 'slug' && self::isPublicSlug($path)) {
                    continue;
                }
                if (isset(self::NOT_SECRET_PLACEHOLDERS[$name])) {
                    continue;
                }
                $this->assertContains(
                    $name,
                    LogTokenRedaction::SECRET_PLACEHOLDERS,
                    $path . ': placeholder {' . $name . '} is neither an identifier nor classified. If it can '
                        . 'grant access, add the route to LogTokenRedaction::TOKENISED_ROUTES; otherwise list it '
                        . 'in NOT_SECRET_PLACEHOLDERS with the reason.'
                );
                $secret = true;
            }

            if (!$secret) {
                continue;
            }

            $sample = (string) preg_replace_callback(
                '/\{([a-zA-Z_]+)\}/',
                static fn(array $p): string => in_array($p[1], LogTokenRedaction::SECRET_PLACEHOLDERS, true)
                    ? 'wordlikesecret'
                    : '12',
                $path
            );
            $this->assertStringNotContainsString(
                'wordlikesecret',
                LogTokenRedaction::redact('"GET ' . $sample . ' HTTP/1.1"'),
                $path . ' carries a token that the support package would copy in clear: add it to '
                    . 'LogTokenRedaction::TOKENISED_ROUTES.'
            );
            $checked++;
        }

        $this->assertGreaterThan(20, $checked, 'the tokenised routes were actually exercised');
    }

    /** No pattern of TOKENISED_ROUTES may outlive the route it was written for. */
    public function testEveryTokenisedRoutePatternNamesARealRoute(): void
    {
        $paths = array_column(\authzRoutes(), 'path');

        foreach (LogTokenRedaction::TOKENISED_ROUTES as $pattern) {
            $prefixed = array_filter($paths, static fn(string $path): bool => str_starts_with($path, $pattern));
            $this->assertNotSame([], $prefixed, $pattern . ' is not (a prefix of) any declared route.');
        }
    }

    private static function isPublicSlug(string $path): bool
    {
        foreach (self::PUBLIC_SLUG_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function testAStackFrameKeepsItsFileAndItsLine(): void
    {
        $lines = [
            'PHP Fatal error: Uncaught X in /home/u/app/core/Help/HelpFrontMatterParser.php:193',
            '#0 /home/u/app/core/Support/SupportPackageController.php(187): build()',
            '#1 /home/u/app/modules/support_dashboard/src/Service/TriageExtractBuilder2.php(50): x()',
            'in /srv/app/templates/config/privacy/request-answer-copy1.html.twig:12',
        ];

        foreach ($lines as $line) {
            $this->assertSame($line, LogTokenRedaction::redact($line));
        }
    }

    public function testASourceFileNameDoesNotShieldATokenisedRoute(): void
    {
        $this->assertStringNotContainsString(
            'aB3xYz',
            LogTokenRedaction::redact('"GET /s/aB3xYz.php HTTP/1.1" 404')
        );
    }

    public function testADoubledSlashAfterAnEscapedHostDoesNotHideATokenisedRoute(): void
    {
        foreach ([
            '{"url":"https:\\/\\/example.org\\/\\/s\\/aB3xYz"}',
            '"GET /s//aB3xYz HTTP/1.1" 302',
            'https://example.org/r///aboardtoken/poll',
        ] as $line) {
            $redacted = LogTokenRedaction::redact($line);
            $this->assertStringNotContainsString('aB3xYz', $redacted, $line);
            $this->assertStringNotContainsString('aboardtoken', $redacted, $line);
        }
    }

    public function testANamedValueIsReadByItsWholeName(): void
    {
        // a status is what a diagnosis reads, and is no secret
        foreach (['error_code=500', 'status_code=404 upstream', 'http_code=502', 'keystate=3'] as $kept) {
            $this->assertSame($kept, LogTokenRedaction::redact($kept));
        }

        // a secret keeps its name whatever precedes the word
        foreach (['apikey=supersecret', 'api_key=supersecret', 'client_secret=supersecret', 'db_password=supersecret'] as $line) {
            $redacted = LogTokenRedaction::redact($line);
            $this->assertStringNotContainsString('supersecret', $redacted, $line);
            $this->assertStringContainsString(LogTokenRedaction::MARKER, $redacted, $line);
        }
    }

    public function testTheTextArgumentsOfAStackFrameAreMasked(): void
    {
        $trace = "PHP Fatal error: Uncaught PDOException in /home/u/app/core/Url/ShortUrlRepository.php:31\n"
            . "#0 /home/u/app/core/Url/ShortUrlRepository.php(31): PDOStatement->execute(Array)\n"
            . "#1 /home/u/app/core/Url/ShortUrlService.php(44): Core\\Url\\ShortUrlRepository->findByCode('aB3xYz')\n"
            . "#2 [internal function]: Core\\Auth\\Mailer->send('O\\'Brien', 12, 'bonjour', NULL)\n"
            . "#3 {main}";

        $redacted = LogTokenRedaction::redact($trace);

        $this->assertStringNotContainsString('aB3xYz', $redacted);
        $this->assertStringNotContainsString('Brien', $redacted);
        $this->assertStringNotContainsString('bonjour', $redacted);
        $this->assertStringContainsString("ShortUrlService.php(44): Core\\Url\\ShortUrlRepository->findByCode('[jeton]')", $redacted);
        $this->assertStringContainsString("->send('[jeton]', 12, '[jeton]', NULL)", $redacted);
        $this->assertStringContainsString('PDOStatement->execute(Array)', $redacted);
        $this->assertSame($redacted, LogTokenRedaction::redact($redacted));
    }

    public function testAFileIsMaskedLineByLineAndKeepsItsLineEndings(): void
    {
        $text = "premier /s/aB3xYz\n\nligne ordinaire\r\ndernier token=abc";

        $this->assertSame(
            "premier /s/[jeton]\n\nligne ordinaire\r\ndernier token=[jeton]",
            LogTokenRedaction::redactLines($text)
        );
    }
}
