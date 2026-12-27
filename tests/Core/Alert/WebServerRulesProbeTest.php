<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Alert;

use Core\Alert\Check\WebServerRulesCheck;
use Core\Alert\Check\WebServerSelfCheckCheck;
use Core\Alert\WebServerRulesProbe;
use Core\Config\SettingService;
use Core\Http\BoundedHttpClient;
use Core\Http\BoundedHttpResponse;
use PHPUnit\Framework\TestCase;

/**
 * The daily self-check of the web server's rules (issue #2104), against a
 * fake web server that reads the witnesses from disk and refuses what it is
 * told to refuse — Apache is not run here.
 */
final class WebServerRulesProbeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/webrules-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/public', 0777, true);
        mkdir($this->root . '/storage', 0777, true);
        touch($this->root . '/public/index.php');
        touch($this->root . '/public/cron.php');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAServerThatRefusesEveryWitnessRaisesNothing(): void
    {
        $server = new FakeWebServer($this->root . '/public', refused: ['dotfile', 'error_log']);
        $probe = $this->probe($server);

        $this->assertSame(['status' => WebServerRulesProbe::OK, 'exposed' => [], 'reason' => ''], $probe->read());
        $this->assertTrue((new WebServerRulesCheck($probe))->read()->underRearm);
        $this->assertFalse((new WebServerSelfCheckCheck($probe))->read()->overTrigger);
        $this->assertSame([], glob($this->root . '/public/{,.}scoutmagic-witness-*', GLOB_BRACE) ?: []);
        $this->assertFileDoesNotExist($this->root . '/public/error_log', 'the witness is removed');
    }

    public function testAServedWitnessIsNamedWithoutItsContent(): void
    {
        $server = new FakeWebServer($this->root . '/public', refused: ['dotfile']);
        $probe = $this->probe($server);

        $this->assertSame(['error_log'], $probe->read()['exposed']);
        $reading = (new WebServerRulesCheck($probe))->read();
        $this->assertTrue($reading->overTrigger);
        $this->assertStringContainsString('error_log', $reading->value);
        $this->assertStringNotContainsString('scoutmagic-witness-', $reading->why);
        $this->assertSame(WebServerRulesCheck::HELP_PATH, $reading->actionUrl);
    }

    /** A real `error_log` is never overwritten nor removed; its first bytes are compared here. */
    public function testARealErrorLogIsLeftAloneAndStillChecked(): void
    {
        file_put_contents($this->root . '/public/error_log', "[26-Dec-2026] PHP Warning: /home/site/x.php\n");
        $server = new FakeWebServer($this->root . '/public', refused: ['dotfile']);

        $this->assertSame(['error_log'], $this->probe($server)->read()['exposed']);
        $this->assertSame(
            "[26-Dec-2026] PHP Warning: /home/site/x.php\n",
            file_get_contents($this->root . '/public/error_log')
        );
    }

    /** In the single-tree layout `storage/` is in the document root, and is asked for too. */
    public function testTheSingleTreeLayoutAlsoAsksForStorageAndAPhpFile(): void
    {
        touch($this->root . '/index.php');
        $server = new FakeWebServer($this->root, refused: []);
        $probe = $this->probe($server);

        $this->assertSame(['dotfile', 'error_log', 'storage_file', 'storage_php'], $probe->read()['exposed']);
        $this->assertSame([], glob($this->root . '/storage/scoutmagic-witness-*') ?: []);
        $this->assertStringContainsString(
            'un fichier PHP du dossier storage/',
            (new WebServerRulesCheck($probe))->read()->why
        );
    }

    public function testNoPublicAddressIsAnImpossibleCheckNotASafeOne(): void
    {
        $probe = new WebServerRulesProbe($this->settings(''), $this->root, new FakeWebServer($this->root . '/public'));

        $this->assertSame(WebServerRulesProbe::IMPOSSIBLE, $probe->read()['status']);
        $this->assertTrue((new WebServerSelfCheckCheck($probe))->read()->overTrigger);
        $rules = (new WebServerRulesCheck($probe))->read();
        $this->assertFalse($rules->overTrigger);
        $this->assertFalse($rules->underRearm, 'an impossible check never clears a standing alert');
    }

    public function testAnUnreachableAddressIsSaidAsSuch(): void
    {
        $server = new FakeWebServer($this->root . '/public', unreachable: true);
        $reading = (new WebServerSelfCheckCheck($this->probe($server)))->read();

        $this->assertTrue($reading->overTrigger);
        $this->assertStringContainsString('pas pu se joindre', $reading->why);
        $this->assertStringContainsString('https://scouts.example.org', $reading->value);
    }

    /**
     * A control the server does not serve as written — a redirect, the
     * wrong site — proves nothing about the witnesses: impossible, and none
     * of them is reported served or refused.
     */
    public function testAControlThatIsNotServedMakesTheCheckImpossible(): void
    {
        $server = new FakeWebServer($this->root . '/public', refused: ['control']);
        $probe = $this->probe($server);

        $this->assertSame(WebServerRulesProbe::IMPOSSIBLE, $probe->read()['status']);
        $this->assertStringContainsString('répond 403', $probe->read()['reason']);
        $this->assertSame(1, $server->requests, 'nothing else is asked once the control fails');
    }

    public function testNoRedirectionIsFollowedAndNoCredentialSent(): void
    {
        $server = new FakeWebServer($this->root . '/public', refused: ['dotfile', 'error_log']);
        $this->probe($server)->read();

        $this->assertSame([0], array_values(array_unique($server->redirects)));
        $this->assertSame([[]], array_values(array_unique($server->headers, SORT_REGULAR)));
        foreach ($server->urls as $url) {
            $this->assertStringStartsWith('https://scouts.example.org/', $url);
        }
    }

    /** One pass for both checks: the witnesses are asked for once. */
    public function testTheTwoChecksShareOnePass(): void
    {
        $server = new FakeWebServer($this->root . '/public', refused: ['dotfile', 'error_log']);
        $probe = $this->probe($server);
        (new WebServerRulesCheck($probe))->read();
        (new WebServerSelfCheckCheck($probe))->read();

        $this->assertSame(3, $server->requests);
    }

    /** A witness that got no answer was not tested: impossible, never « all refused ». */
    public function testAWitnessWithoutAnswerMakesTheCheckImpossible(): void
    {
        $server = new FakeWebServer($this->root . '/public', refused: ['dotfile'], silent: ['error_log']);
        $probe = $this->probe($server);

        $this->assertSame(WebServerRulesProbe::IMPOSSIBLE, $probe->read()['status']);
        $this->assertStringContainsString('error_log', $probe->read()['reason']);
        $this->assertFalse((new WebServerRulesCheck($probe))->read()->underRearm);
    }

    /** …but a witness served is reported even when another went untested. */
    public function testAServedWitnessIsReportedWhateverWentUntested(): void
    {
        $server = new FakeWebServer($this->root . '/public', silent: ['error_log']);

        $this->assertSame(['dotfile'], $this->probe($server)->read()['exposed']);
    }

    /** A witness that could not be written was not tested either. */
    public function testAWitnessThatCannotBeWrittenMakesTheCheckImpossible(): void
    {
        touch($this->root . '/index.php');
        rmdir($this->root . '/storage');
        touch($this->root . '/storage');
        $server = new FakeWebServer($this->root, refused: ['dotfile', 'error_log']);
        $probe = $this->probe($server);

        $this->assertSame(WebServerRulesProbe::IMPOSSIBLE, $probe->read()['status']);
        $this->assertStringContainsString('storage/', $probe->read()['reason']);
    }

    /** In the single-tree layout PHP's own log under storage/logs/ is asked for, never written. */
    public function testTheConfinedPhpLogIsAskedForWhenItExists(): void
    {
        touch($this->root . '/index.php');
        mkdir($this->root . '/storage/logs');
        file_put_contents($this->root . '/storage/logs/php-errors.log', "[27-Dec-2026] PHP Notice\n");
        $server = new FakeWebServer($this->root, refused: ['dotfile', 'error_log', 'storage_php']);

        $this->assertSame(['storage_file', 'php_error_log'], $this->probe($server)->read()['exposed']);
        $this->assertSame(
            "[27-Dec-2026] PHP Notice\n",
            file_get_contents($this->root . '/storage/logs/php-errors.log')
        );

        unlink($this->root . '/storage/logs/php-errors.log');
        $this->assertNotContains('php_error_log', $this->probe($server)->read()['exposed']);
        $this->assertFileDoesNotExist($this->root . '/storage/logs/php-errors.log', 'never written');
    }

    /**
     * A witness somebody else wrote to meanwhile — a PHP worker with a
     * host-locked `error_log` — is left with what it holds.
     */
    public function testAWitnessChangedMeanwhileIsNotRemoved(): void
    {
        $server = new FakeWebServer(
            $this->root . '/public',
            refused: ['dotfile', 'error_log'],
            onRequest: function (string $path): void {
                if ($path === '/error_log') {
                    file_put_contents($this->root . '/public/error_log', "PHP Warning\n", FILE_APPEND);
                }
            }
        );
        $this->probe($server)->read();

        $this->assertStringEndsWith("PHP Warning\n", (string) file_get_contents($this->root . '/public/error_log'));
    }

    public function testOnlyAPlainWebAddressIsUsed(): void
    {
        $this->assertSame(
            'https://scouts.example.org/unite',
            WebServerRulesProbe::baseUrl('https://scouts.example.org/unite/')
        );
        $this->assertNull(WebServerRulesProbe::baseUrl(''));
        $this->assertNull(WebServerRulesProbe::baseUrl('ftp://scouts.example.org'));
        $this->assertNull(WebServerRulesProbe::baseUrl('https://user:pass@scouts.example.org'));
        $this->assertNull(WebServerRulesProbe::baseUrl('https://scouts.example.org/?x=1'));
    }

    private function probe(FakeWebServer $server): WebServerRulesProbe
    {
        return new WebServerRulesProbe($this->settings('https://scouts.example.org/'), $this->root, $server);
    }

    private function settings(string $baseUrl): SettingService
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnMap([['base_url', null, $baseUrl]]);

        return $settings;
    }
}

/**
 * Serves the files under its document root, as Apache would with the rules
 * applied or not: a witness named in `$refused` answers 403.
 */
final class FakeWebServer extends BoundedHttpClient
{
    public int $requests = 0;

    /** @var list<string> */
    public array $urls = [];

    /** @var list<int> */
    public array $redirects = [];

    /** @var list<list<string>> */
    public array $headers = [];

    /**
     * @param list<string> $refused witness kinds: control, dotfile, error_log, storage_file, storage_php
     * @param list<string> $silent  witness kinds that get no answer at all, as a timeout
     */
    public function __construct(
        private readonly string $documentRoot,
        private readonly array $refused = [],
        private readonly bool $unreachable = false,
        private readonly array $silent = [],
        private readonly ?\Closure $onRequest = null
    ) {
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        float $timeoutSeconds = 10.0,
        ?float $connectTimeoutSeconds = null,
        ?int $maxBytes = null,
        int $maxRedirects = 0
    ): BoundedHttpResponse {
        $this->requests++;
        $this->urls[] = $url;
        $this->redirects[] = $maxRedirects;
        $this->headers[] = $headers;
        if ($this->unreachable) {
            return new BoundedHttpResponse([], null, false, 'Could not resolve host');
        }

        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        if ($this->onRequest !== null) {
            ($this->onRequest)($path);
        }
        if (in_array(self::kind($path), $this->silent, true)) {
            return new BoundedHttpResponse([], null, true, 'Operation timed out');
        }
        $file = $this->documentRoot . $path;
        if (in_array(self::kind($path), $this->refused, true)) {
            return new BoundedHttpResponse(['HTTP/1.1 403 Forbidden'], 'Forbidden');
        }
        if (!is_file($file)) {
            return new BoundedHttpResponse(['HTTP/1.1 404 Not Found'], '<html>Page introuvable</html>');
        }
        $content = (string) file_get_contents($file);
        if (str_ends_with($file, '.php') && preg_match("/echo '([^']+)'/", $content, $m) === 1) {
            $content = $m[1];
        }

        return new BoundedHttpResponse(['HTTP/1.1 200 OK'], $content);
    }

    private static function kind(string $path): string
    {
        return match (true) {
            str_starts_with($path, '/storage/') && str_ends_with($path, '.php') => 'storage_php',
            str_starts_with($path, '/storage/') => 'storage_file',
            str_starts_with($path, '/.') => 'dotfile',
            $path === '/error_log' => 'error_log',
            default => 'control',
        };
    }
}
